<?php

namespace App\Delivery;

use App\Enums\Channel;
use App\Enums\MessageStatus;
use App\Models\Campaign;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A campaign's delivery as the dashboard shows it (DECISIONS.md §17), computed from the messages on every request:
 * reloading the page continues where the delivery is.
 *
 * States: `draft` (not approved), `not_sent` (approved before sending existed: never sent), `sending` (some message
 * is not final yet) and `done`.
 */
final class DeliveryReport
{
    public const int LISTED = 50;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Campaign $campaign): array
    {
        $rows = DB::table('messages')
            ->where('campaign_id', $campaign->id)
            ->groupBy('channel', 'status')
            ->select(['channel', 'status'])
            ->selectRaw('count(*) as messages, sum(attempts) as attempts, count(*) filter (where attempts > 1) as retried')
            ->get();

        $empty = ['total' => 0, 'pending' => 0, 'attempts' => 0, 'retried' => 0]
            + array_fill_keys(array_map(fn (MessageStatus $status): string => $status->value, MessageStatus::cases()), 0);
        /** @var array<string, array<string, int>> $channels */
        $channels = array_fill_keys(array_map(fn (Channel $channel): string => $channel->value, Channel::cases()), $empty);
        $total = 0;
        $pending = 0;

        foreach ($rows as $row) {
            $messages = (int) $row->messages;
            $open = MessageStatus::from($row->status)->isFinal() ? 0 : $messages;
            $channels[$row->channel][$row->status] += $messages;
            $channels[$row->channel]['total'] += $messages;
            $channels[$row->channel]['pending'] += $open;
            $channels[$row->channel]['attempts'] += (int) $row->attempts;
            $channels[$row->channel]['retried'] += (int) $row->retried;
            $total += $messages;
            $pending += $open;
        }

        return [
            'campaign' => [
                'id' => $campaign->id,
                'brief' => $campaign->brief,
                'status' => $campaign->status->value,
                'approved_revision' => $campaign->approved_revision,
                'approved_at' => $campaign->approved_at?->toIso8601String(),
            ],
            'state' => match (true) {
                ! $campaign->isApproved() => 'draft',
                $total === 0 => 'not_sent',
                $pending > 0 => 'sending',
                default => 'done',
            },
            'total' => $total,
            'pending' => $pending,
            'channels' => $channels,
            'finished_at' => $pending === 0 && $total > 0 ? $this->finishedAt($campaign) : null,
            'messages' => $this->messages($campaign),
        ];
    }

    private function finishedAt(Campaign $campaign): ?string
    {
        $last = Message::query()->where('campaign_id', $campaign->id)->max('finished_at');

        return is_string($last) ? CarbonImmutable::parse($last)->toIso8601String() : null;
    }

    /**
     * Problems first (unknown, failed, retrying, skipped), then the most recently changed.
     *
     * @return list<array<string, mixed>>
     */
    private function messages(Campaign $campaign): array
    {
        return array_values(Message::query()
            ->where('campaign_id', $campaign->id)
            ->orderByRaw("case status when 'unknown' then 0 when 'failed' then 1 when 'retrying' then 2 when 'skipped' then 3 when 'sending' then 4 else 5 end")
            ->orderByDesc('updated_at')
            ->orderBy('id')
            ->limit(self::LISTED)
            ->get()
            ->map(fn (Message $message): array => [
                'id' => $message->id,
                'channel' => $message->channel->value,
                'recipient_id' => $message->recipient_id,
                'recipient_name' => $message->recipient_name,
                'address' => $message->address,
                'subject' => $message->subject,
                'body' => $message->body,
                'status' => $message->status->value,
                'attempts' => $message->attempts,
                'outcome_unknown' => $message->outcome_unknown,
                'skip_reason' => $message->skip_reason,
                'last_error' => $message->last_error,
                'provider_message_id' => $message->provider_message_id,
                'next_attempt_at' => $message->next_attempt_at?->toIso8601String(),
                'updated_at' => $message->updated_at->toIso8601String(),
            ])
            ->all());
    }
}

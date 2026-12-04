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
 * States: `draft` (not approved), `not_sent` (approved before sending existed: never sent), `scheduled` (waiting for
 * the time it was scheduled for, §24), `cancelled` (its schedule was cancelled before that time: nothing was sent),
 * `sending` (some message is not final yet) and `done`. The deadline counts from the delivery's start, so a campaign
 * waiting for its time is never shown as late.
 *
 * Per channel also the provider calls made for the campaign's messages and how many got a 429; the reasons messages ended as
 * failed, skipped or unknown; and once delivery is done, the comparison with the provider's records (§21).
 */
final readonly class DeliveryReport
{
    public const int LISTED = 50;

    public const int REASONS = 10;

    public function __construct(private ProviderReconciliation $reconciliation) {}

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

        $empty = ['total' => 0, 'pending' => 0, 'attempts' => 0, 'retried' => 0, 'calls' => 0, 'rate_limited' => 0]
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

        $calls = DB::table('provider_calls')
            ->where('campaign_id', $campaign->id)
            ->whereIn('kind', ['send', 'lookup'])
            ->groupBy('channel')
            ->select('channel')
            ->selectRaw("count(*) as calls, count(*) filter (where outcome = 'rate_limited') as rate_limited")
            ->get();

        foreach ($calls as $row) {
            if (isset($channels[$row->channel])) {
                $channels[$row->channel]['calls'] = (int) $row->calls;
                $channels[$row->channel]['rate_limited'] = (int) $row->rate_limited;
            }
        }

        $start = $campaign->deliveryStartsAt();

        return [
            'campaign' => [
                'id' => $campaign->id,
                'brief' => $campaign->brief,
                'status' => $campaign->status->value,
                'approved_revision' => $campaign->approved_revision,
                'approved_at' => $campaign->approved_at?->toIso8601String(),
                'scheduled_for' => $campaign->scheduled_for?->toIso8601String(),
                'schedule_cancelled_at' => $campaign->schedule_cancelled_at?->toIso8601String(),
            ],
            'state' => match (true) {
                ! $campaign->isApproved() => 'draft',
                $total === 0 => 'not_sent',
                $campaign->schedule_cancelled_at !== null => 'cancelled',
                $pending > 0 && $campaign->scheduled_for?->isFuture() === true => 'scheduled',
                $pending > 0 => 'sending',
                default => 'done',
            },
            'starts_at' => $total > 0 ? $start?->toIso8601String() : null,
            'deadline_at' => $total > 0 ? $start?->addMinutes((int) config('delivery.job_deadline_minutes'))->toIso8601String() : null,
            'total' => $total,
            'pending' => $pending,
            'channels' => $channels,
            'finished_at' => $pending === 0 && $total > 0 ? $this->finishedAt($campaign) : null,
            'reasons' => $this->reasons($campaign),
            'reconciliation' => $pending === 0 && $total > 0 ? $this->reconciliation->forCampaign($campaign) : null,
            'messages' => $this->messages($campaign),
        ];
    }

    /**
     * Why messages ended unsent or with an unknown outcome, most frequent first: the skip reason, or the last error.
     *
     * @return list<array{channel: string, status: string, skip_reason: string|null, reason: string|null, count: int}>
     */
    private function reasons(Campaign $campaign): array
    {
        return array_values(DB::table('messages')
            ->where('campaign_id', $campaign->id)
            ->whereIn('status', [MessageStatus::Failed->value, MessageStatus::Skipped->value, MessageStatus::Unknown->value])
            ->groupBy('channel', 'status', 'skip_reason', 'last_error')
            ->select(['channel', 'status', 'skip_reason', 'last_error'])
            ->selectRaw('count(*) as count')
            ->orderByDesc('count')
            ->orderBy('channel')
            ->limit(self::REASONS)
            ->get()
            ->map(fn (object $row): array => [
                'channel' => $row->channel,
                'status' => $row->status,
                'skip_reason' => $row->skip_reason,
                'reason' => $row->last_error,
                'count' => (int) $row->count,
            ])
            ->all());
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

<?php

namespace App\Delivery;

use App\Audience\AudienceState;
use App\Enums\Channel;
use App\Enums\MessageStatus;
use App\Generation\Draft;
use App\Generation\MessageTemplate;
use App\Jobs\SendMessage;
use App\Models\Campaign;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use LogicException;

/**
 * Turns an approval into messages and queued jobs (DECISIONS.md §17). Runs inside the approval's transaction: the
 * jobs go to the database queue on the same connection (§3), so the approval, the messages and the jobs are
 * committed together or not at all.
 *
 * One message per person and channel that the approved audience reaches, with the approved revision filled in with
 * that person's approved values: exactly what the preview of the approved campaign shows. No one else is ever added.
 *
 * Every message carries when its delivery starts (`not_before`, §24): the approval, or the time the delivery was
 * scheduled for. A scheduled delivery's jobs are queued with that delay, in the database like everything else, so a
 * restart loses nothing; MessageSender never calls before that time anyway, and counts the deadline from it.
 */
final readonly class DeliveryScheduler
{
    private const int CHUNK = 500;

    public function schedule(Campaign $campaign, AudienceState $audience, Draft $draft, CarbonImmutable $startsAt): int
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Messages and their jobs must be written in the approval transaction.');
        }

        $now = now();
        $rows = [];

        foreach ($audience->members as $member) {
            $values = ['first_name' => $member['first_name'], 'last_name' => $member['last_name'], 'city' => $member['city']];
            $base = [
                'campaign_id' => $campaign->id,
                'recipient_id' => $member['id'],
                'recipient_name' => trim("{$member['first_name']} {$member['last_name']}"),
                'status' => MessageStatus::Queued->value,
                'not_before' => $startsAt,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if ($member['sms_reachable'] && $member['phone'] !== null) {
                $rows[] = [...$base, 'channel' => Channel::Sms->value, 'address' => $member['phone'], 'subject' => null,
                    'body' => MessageTemplate::render($draft->smsText, $values), 'idempotency_key' => (string) Str::uuid()];
            }

            if ($member['email_reachable'] && $member['email'] !== null) {
                $rows[] = [...$base, 'channel' => Channel::Email->value, 'address' => $member['email'],
                    'subject' => MessageTemplate::render($draft->emailSubject, $values),
                    'body' => MessageTemplate::render($draft->emailBody, $values), 'idempotency_key' => (string) Str::uuid()];
            }
        }

        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            DB::table('messages')->insert($chunk);
        }

        $queue = Queue::connection('database');
        $delayed = $startsAt->isFuture();
        Message::query()->where('campaign_id', $campaign->id)->orderBy('id')->pluck('id')
            ->chunk(self::CHUNK)
            ->each(fn ($ids) => $queue->bulk($ids->map(
                fn (int $id): SendMessage => $delayed ? (new SendMessage($id))->delay($startsAt) : new SendMessage($id),
            )->values()->all()));

        return count($rows);
    }
}

<?php

namespace App\Delivery;

use App\Audience\AudienceState;
use App\Enums\Channel;
use App\Enums\Language;
use App\Enums\MessageStatus;
use App\Generation\Content;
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
 * In an A/B campaign (§25) each person's messages are written from the variant VariantSplit deals them, and the
 * message keeps that variant: it is decided here once, with the text, and never again. The same goes for the
 * language (§26): the approved audience says which language each person gets, and the message is written in it and
 * keeps it. A locale changed after approval changes no message.
 *
 * Every message carries when its delivery starts (`not_before`, §24): the approval, or the time the delivery was
 * scheduled for. A scheduled delivery's jobs are queued with that delay, in the database like everything else, so a
 * restart loses nothing; MessageSender never calls before that time anyway, and counts the deadline from it.
 */
final readonly class DeliveryScheduler
{
    private const int CHUNK = 500;

    /**
     * @param  Content|null  $variantB  variant B of an A/B campaign; `$content` is then variant A
     */
    public function schedule(Campaign $campaign, AudienceState $audience, Content $content, CarbonImmutable $startsAt, ?Content $variantB = null): int
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Messages and their jobs must be written in the approval transaction.');
        }

        $now = now();
        $rows = [];
        $assignment = $variantB === null ? [] : VariantSplit::assign($campaign->id, $audience);

        foreach ($audience->members as $member) {
            $variant = $assignment[$member['id']] ?? null;
            $language = Language::from($member['language']);
            $texts = ($variant === 'b' && $variantB !== null ? $variantB : $content)->in($language);
            $values = ['first_name' => $member['first_name'], 'last_name' => $member['last_name'], 'city' => $member['city']];
            $base = [
                'campaign_id' => $campaign->id,
                'recipient_id' => $member['id'],
                'recipient_name' => trim("{$member['first_name']} {$member['last_name']}"),
                'status' => MessageStatus::Queued->value,
                'variant' => $variant,
                'language' => $language->value,
                'not_before' => $startsAt,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if ($member['sms_reachable'] && $member['phone'] !== null) {
                $rows[] = [...$base, 'channel' => Channel::Sms->value, 'address' => $member['phone'], 'subject' => null,
                    'body' => MessageTemplate::render($texts->smsText, $values), 'idempotency_key' => (string) Str::uuid()];
            }

            if ($member['email_reachable'] && $member['email'] !== null) {
                $rows[] = [...$base, 'channel' => Channel::Email->value, 'address' => $member['email'],
                    'subject' => MessageTemplate::render($texts->emailSubject, $values),
                    'body' => MessageTemplate::render($texts->emailBody, $values), 'idempotency_key' => (string) Str::uuid()];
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

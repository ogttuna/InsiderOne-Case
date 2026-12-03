<?php

namespace App\Delivery;

use App\Enums\Channel;
use App\Enums\MessageStatus;
use App\Models\Campaign;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Compares a finished campaign's messages with the provider's own records (DECISIONS.md §21): what the provider says
 * it accepted against what we recorded. Only finished campaigns are compared, since an open message may still change.
 * Nothing local is changed: a final status stays final (§18), and a difference is only reported.
 *
 * Differences (`mismatch`): the provider accepted a message we recorded as failed or skipped, a sent message is not in
 * its records or has another id there, or it holds a message of the campaign we do not know. Notes (`info`): what the
 * provider holds for a message whose outcome we never learned.
 *
 * The result is stored in `provider_reconciliations` and asked again once it is older than
 * `reconcile_after_seconds` (a call still under way may arrive late), or `reconcile_retry_seconds` after a failure.
 * Asking takes a slot of the channel's rate limit, like every provider call (§19), and a 429 pauses the channel for
 * the provider's Retry-After, like a 429 on a send (§18). A list that cannot be trusted is no comparison: the result
 * is then an error, never a difference or a clean match (ProviderClient::acceptedMessages()).
 */
final readonly class ProviderReconciliation
{
    public const int LISTED_ISSUES = 50;

    public function __construct(
        private ProviderClient $provider,
        private ChannelRateLimiter $limiter,
    ) {}

    /**
     * The campaign's comparison, made now if it is due; null while its delivery is not finished.
     *
     * @return array<string, mixed>|null
     */
    public function forCampaign(Campaign $campaign): ?array
    {
        if (! $this->finished($campaign->id)) {
            return null;
        }

        $found = DB::table('provider_reconciliations')->where('campaign_id', $campaign->id)->first();
        $stored = $found === null ? null : (array) $found;

        if ($stored === null || $this->due($stored)) {
            return $this->check($campaign);
        }

        return self::view($stored);
    }

    /**
     * Compares up to $limit finished campaigns whose comparison is missing or due, newest first.
     */
    public function checkDue(int $limit): void
    {
        $now = now()->toImmutable();
        $ids = DB::table('campaigns')
            ->whereExists(fn ($query) => $query->from('messages')->whereColumn('messages.campaign_id', 'campaigns.id'))
            ->whereNotExists(fn ($query) => $query->from('messages')->whereColumn('messages.campaign_id', 'campaigns.id')
                ->whereNotIn('status', MessageStatus::finalValues()))
            ->whereNotExists(fn ($query) => $query->from('provider_reconciliations')
                ->whereColumn('provider_reconciliations.campaign_id', 'campaigns.id')
                ->where(fn ($fresh) => $fresh
                    ->where(fn ($ok) => $ok->whereNull('error')->where('checked_at', '>', $now->subSeconds((int) config('delivery.reconcile_after_seconds'))))
                    ->orWhere(fn ($failed) => $failed->whereNotNull('error')->where('checked_at', '>', $now->subSeconds((int) config('delivery.reconcile_retry_seconds'))))))
            ->orderByDesc('id')
            ->limit($limit)
            ->pluck('id');

        foreach (Campaign::query()->whereKey($ids)->get() as $campaign) {
            $this->check($campaign);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function check(Campaign $campaign): array
    {
        $issues = [];
        $acceptedTotal = 0;
        $error = null;

        foreach (Channel::cases() as $channel) {
            $local = DB::table('messages')
                ->where('campaign_id', $campaign->id)
                ->where('channel', $channel->value)
                ->get(['id', 'idempotency_key', 'status', 'provider_message_id', 'recipient_name'])
                ->keyBy('idempotency_key');

            if ($local->isEmpty()) {
                continue;
            }

            $wait = $this->limiter->acquire($channel);

            if ($wait !== null) {
                $error = "{$this->label($channel)} kanalı şu an meşgul (hız sınırı ya da sağlayıcının istediği bekleme); karşılaştırma sonra yeniden denenecek.";
                break;
            }

            $limit = $local->count() + 100;

            try {
                $accepted = $this->provider->acceptedMessages($campaign, $channel, $limit);
            } catch (ProviderUnavailable $exception) {
                if ($exception->retryAfterSeconds !== null) {
                    $this->limiter->pause($channel, $exception->retryAfterSeconds);
                }

                $error = "{$this->label($channel)}: {$exception->getMessage()}";
                break;
            }

            if (count($accepted) >= $limit) {
                $error = "{$this->label($channel)}: provider listesi kesilmiş olabilir ({$limit} kayıt); karşılaştırma eksik kalır.";
                break;
            }

            $acceptedTotal += count($accepted);

            foreach ($local as $key => $message) {
                $providerId = $accepted[$key] ?? null;
                $type = match ($message->status) {
                    MessageStatus::Sent->value => match (true) {
                        $providerId === null => 'sent_not_found',
                        $providerId !== $message->provider_message_id => 'id_differs',
                        default => null,
                    },
                    MessageStatus::Failed->value => $providerId === null ? null : 'accepted_but_failed',
                    MessageStatus::Skipped->value => $providerId === null ? null : 'accepted_but_skipped',
                    MessageStatus::Unknown->value => $providerId === null ? 'unknown_not_found' : 'unknown_accepted',
                    default => null,
                };

                if ($type !== null) {
                    $issues[] = [
                        'type' => $type,
                        'severity' => str_starts_with($type, 'unknown_') ? 'info' : 'mismatch',
                        'channel' => $channel->value,
                        'message_id' => $message->id,
                        'recipient_name' => $message->recipient_name,
                        'status' => $message->status,
                        'provider_message_id' => $providerId,
                    ];
                }
            }

            foreach (array_diff_key($accepted, $local->all()) as $providerId) {
                $issues[] = [
                    'type' => 'unexpected',
                    'severity' => 'mismatch',
                    'channel' => $channel->value,
                    'message_id' => null,
                    'recipient_name' => null,
                    'status' => null,
                    'provider_message_id' => $providerId,
                ];
            }
        }

        $mismatches = count(array_filter($issues, fn (array $issue): bool => $issue['severity'] === 'mismatch'));
        // A mismatch first, so the stored list (capped) keeps the important ones.
        usort($issues, fn (array $a, array $b): int => [$a['severity'] === 'info', $a['message_id']] <=> [$b['severity'] === 'info', $b['message_id']]);
        $row = [
            'campaign_id' => $campaign->id,
            'checked_at' => now(),
            'provider_accepted' => $error === null ? $acceptedTotal : null,
            'mismatches' => $error === null ? $mismatches : null,
            'issues' => json_encode($error === null ? array_slice($issues, 0, self::LISTED_ISSUES) : [], JSON_THROW_ON_ERROR),
            'error' => $error,
        ];

        DB::table('provider_reconciliations')->upsert($row, ['campaign_id'], ['checked_at', 'provider_accepted', 'mismatches', 'issues', 'error']);

        return self::view($row);
    }

    private function finished(int $campaignId): bool
    {
        $open = DB::table('messages')
            ->where('campaign_id', $campaignId)
            ->selectRaw('count(*) as total, count(*) filter (where status not in ('.implode(',', array_fill(0, count(MessageStatus::finalValues()), '?')).')) as open', MessageStatus::finalValues())
            ->first();

        return $open !== null && (int) $open->total > 0 && (int) $open->open === 0;
    }

    /**
     * @param  array<string, mixed>  $stored
     */
    private function due(array $stored): bool
    {
        $age = (int) CarbonImmutable::parse((string) $stored['checked_at'])->diffInSeconds(now(), true);

        return $age >= (int) config($stored['error'] === null ? 'delivery.reconcile_after_seconds' : 'delivery.reconcile_retry_seconds');
    }

    private function label(Channel $channel): string
    {
        return $channel === Channel::Sms ? 'SMS' : 'E-posta';
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function view(array $row): array
    {
        /** @var list<array<string, mixed>> $issues */
        $issues = json_decode((string) $row['issues'], true, flags: JSON_THROW_ON_ERROR);
        $checkedAt = $row['checked_at'];

        return [
            'checked_at' => ($checkedAt instanceof \DateTimeInterface ? CarbonImmutable::instance($checkedAt) : CarbonImmutable::parse((string) $checkedAt))->toIso8601String(),
            'provider_accepted' => $row['provider_accepted'] === null ? null : (int) $row['provider_accepted'],
            'mismatches' => $row['mismatches'] === null ? null : (int) $row['mismatches'],
            'issues' => $issues,
            'error' => $row['error'],
        ];
    }
}

<?php

namespace App\Monitoring;

use App\Delivery\ChannelRateLimiter;
use App\Delivery\ProviderReconciliation;
use App\Enums\Channel;
use App\Enums\MessageStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * GET /api/metrics (R-15, DECISIONS.md §21): delivery across all campaigns, read from the database on every request.
 *
 * - Per channel: messages by status, attempts and retries; provider calls with their outcomes (429s, no answer, …),
 *   the call rate now and its highest value over the last five minutes; whether the channel is paused by a 429.
 * - The queue: waiting jobs, the age of the oldest due one, jobs left by a stopped worker, jobs going round with an
 *   exception on every run.
 * - Messages still open after their delivery deadline, and messages whose outcome is unknown.
 * - The comparison with the provider's records. Before answering, up to two finished campaigns whose comparison is
 *   missing or old are compared (ProviderReconciliation), so the figures include recently finished deliveries.
 */
final readonly class DeliveryMetrics
{
    private const int RECONCILE_PER_REQUEST = 2;

    public function __construct(
        private DeliveryWatch $watch,
        private ProviderReconciliation $reconciliation,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $this->reconciliation->checkDue(self::RECONCILE_PER_REQUEST);
        $now = now()->toImmutable();
        $channels = $this->channels($now);
        $overdue = $this->watch->overdue($now);

        return [
            'generated_at' => $now->toIso8601String(),
            'channels' => $channels,
            'queue' => $this->watch->queue($now),
            'delivery' => [
                'open_messages' => array_sum(array_map(fn (array $channel): int => $channel['messages']['open'], $channels)),
                'unknown_messages' => array_sum(array_map(fn (array $channel): int => $channel['messages']['unknown'], $channels)),
                'overdue_open_messages' => $overdue['count'],
                'deadline_minutes' => $overdue['deadline_minutes'],
                'overdue' => $overdue['listed'],
            ],
            'reconciliation' => $this->reconciliationSummary(),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function channels(CarbonImmutable $now): array
    {
        $statuses = array_map(fn (MessageStatus $status): string => $status->value, MessageStatus::cases());
        $result = [];

        foreach (Channel::cases() as $channel) {
            $result[$channel->value] = [
                'messages' => array_fill_keys($statuses, 0) + ['total' => 0, 'open' => 0],
                'attempts' => 0,
                'retried_messages' => 0,
                'calls' => [
                    'total' => 0, 'sends' => 0, 'lookups' => 0, 'lists' => 0, 'accepted' => 0, 'rate_limited' => 0, 'temporary' => 0,
                    'permanent' => 0, 'no_answer' => 0, 'last_minute' => 0, 'per_second_last_10s' => 0.0,
                    'peak_per_second_last_5m' => 0, 'rate_limited_last_5m' => 0,
                ],
                'rate_limit' => ['per_second' => ChannelRateLimiter::perSecond(), 'paused_until' => null],
            ];
        }

        $messages = DB::table('messages')
            ->groupBy('channel', 'status')
            ->select(['channel', 'status'])
            ->selectRaw('count(*) as messages, sum(attempts) as attempts, count(*) filter (where attempts > 1) as retried')
            ->get();

        foreach ($messages as $row) {
            if (! isset($result[$row->channel])) {
                continue;
            }
            $count = (int) $row->messages;
            $result[$row->channel]['messages'][$row->status] += $count;
            $result[$row->channel]['messages']['total'] += $count;
            $result[$row->channel]['messages']['open'] += MessageStatus::from($row->status)->isFinal() ? 0 : $count;
            $result[$row->channel]['attempts'] += (int) $row->attempts;
            $result[$row->channel]['retried_messages'] += (int) $row->retried;
        }

        $at = fn (CarbonImmutable $time): string => $time->format('Y-m-d H:i:s.uP');
        $calls = DB::table('provider_calls')
            ->groupBy('channel')
            ->select('channel')
            ->selectRaw('count(*) as total')
            ->selectRaw("count(*) filter (where kind = 'send') as sends")
            ->selectRaw("count(*) filter (where kind = 'lookup') as lookups")
            ->selectRaw("count(*) filter (where kind = 'list') as lists")
            ->selectRaw("count(*) filter (where outcome = 'accepted') as accepted")
            ->selectRaw("count(*) filter (where outcome = 'rate_limited') as rate_limited")
            ->selectRaw("count(*) filter (where outcome = 'temporary') as temporary")
            ->selectRaw("count(*) filter (where outcome = 'permanent') as permanent")
            ->selectRaw("count(*) filter (where outcome = 'no_answer') as no_answer")
            ->selectRaw('count(*) filter (where created_at > ? and created_at <= ?) as last_minute', [$at($now->subMinute()), $at($now)])
            ->selectRaw('count(*) filter (where created_at > ? and created_at <= ?) as last_10s', [$at($now->subSeconds(10)), $at($now)])
            ->selectRaw("count(*) filter (where outcome = 'rate_limited' and created_at > ?) as rate_limited_last_5m", [$at($now->subMinutes(5))])
            ->get();

        foreach ($calls as $row) {
            if (! isset($result[$row->channel])) {
                continue;
            }
            $result[$row->channel]['calls'] = [
                'total' => (int) $row->total,
                'sends' => (int) $row->sends,
                'lookups' => (int) $row->lookups,
                'lists' => (int) $row->lists,
                'accepted' => (int) $row->accepted,
                'rate_limited' => (int) $row->rate_limited,
                'temporary' => (int) $row->temporary,
                'permanent' => (int) $row->permanent,
                'no_answer' => (int) $row->no_answer,
                'last_minute' => (int) $row->last_minute,
                'per_second_last_10s' => round((int) $row->last_10s / 10, 1),
                'peak_per_second_last_5m' => 0,
                'rate_limited_last_5m' => (int) $row->rate_limited_last_5m,
            ];
        }

        // The most calls within any one second (a sliding window), the provider's own measure of its limit.
        $peaks = DB::select(
            "select channel, max(calls) as peak from (
                 select channel, count(*) over (partition by channel order by created_at
                     range between interval '999999 microseconds' preceding and current row) as calls
                 from provider_calls where created_at > ?
             ) as windows group by channel",
            [$at($now->subMinutes(5))],
        );

        foreach ($peaks as $row) {
            if (isset($result[$row->channel])) {
                $result[$row->channel]['calls']['peak_per_second_last_5m'] = (int) $row->peak;
            }
        }

        $nowUs = (int) $now->getPreciseTimestamp(6);

        foreach (DB::table('channel_rate_limits')->get(['channel', 'paused_until_us']) as $row) {
            if (isset($result[$row->channel]) && (int) $row->paused_until_us > $nowUs) {
                $result[$row->channel]['rate_limit']['paused_until'] = CarbonImmutable::createFromTimestampUTC(intdiv((int) $row->paused_until_us, 1_000_000))->toIso8601String();
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function reconciliationSummary(): array
    {
        $rows = DB::table('provider_reconciliations')->orderByDesc('campaign_id')->get();
        $finished = DB::table('campaigns')
            ->whereExists(fn ($query) => $query->from('messages')->whereColumn('messages.campaign_id', 'campaigns.id'))
            ->whereNotExists(fn ($query) => $query->from('messages')->whereColumn('messages.campaign_id', 'campaigns.id')
                ->whereNotIn('status', MessageStatus::finalValues()))
            ->pluck('id');
        $issues = [];

        foreach ($rows->where('mismatches', '>', 0) as $row) {
            foreach (json_decode((string) $row->issues, true, flags: JSON_THROW_ON_ERROR) as $issue) {
                if ($issue['severity'] === 'mismatch' && count($issues) < DeliveryWatch::LISTED) {
                    $issues[] = ['campaign_id' => (int) $row->campaign_id, ...$issue];
                }
            }
        }

        return [
            'finished_campaigns' => $finished->count(),
            'checked_campaigns' => $rows->whereNull('error')->count(),
            'unchecked_campaigns' => $finished->diff($rows->whereNull('error')->pluck('campaign_id'))->count(),
            'failed_checks' => $rows->whereNotNull('error')->count(),
            'mismatches' => (int) $rows->sum('mismatches'),
            'campaigns_with_mismatches' => $rows->where('mismatches', '>', 0)->count(),
            'last_checked_at' => $rows->max('checked_at') === null ? null : CarbonImmutable::parse((string) $rows->max('checked_at'))->toIso8601String(),
            'issues' => $issues,
        ];
    }
}

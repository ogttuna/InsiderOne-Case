<?php

namespace Tests\Feature;

use App\Audience\SegmentRule;
use App\Campaigns\CampaignReview;
use App\Enums\MessageStatus;
use App\Generation\Draft;
use App\Models\Campaign;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Database\Seeders\ReferenceAudienceSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ExampleBrief;
use Tests\Support\FakeProvider;
use Tests\Support\RunsQueue;
use Tests\Support\SilentServer;
use Tests\Support\Texts;
use Tests\TestCase;

/**
 * Metrics and readiness (R-15, R-16, DECISIONS.md §21) on committed data, with Laravel's real worker and the provider
 * faked in-process. Committed, because a real database error inside a job would abort a test wrapped in a
 * transaction. The reference campaign: SMS to K1 (+…01) and K2 (+…02), email to K1 (k1@) and K3 (k3@).
 */
class MonitoringTest extends TestCase
{
    use DatabaseTruncation;
    use RunsQueue;

    private const string K1_SMS = '+9990000000001';

    private const string K2_SMS = '+9990000000002';

    private const string K1_EMAIL = 'k1@example.com';

    private FakeProvider $provider;

    private Campaign $campaign;

    /** @var array{host: mixed, port: mixed}|null the database's real address, while a test points elsewhere */
    private ?array $database = null;

    private ?SilentServer $silent = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:30:00', 'UTC'));
        Sleep::fake(syncWithCarbon: true);
        $this->seed(ReferenceAudienceSeeder::class);
        $this->provider = FakeProvider::install();
        $this->campaign = app(CampaignReview::class)->create(
            'Örnek brief',
            SegmentRule::fromArray(ExampleBrief::rule()),
            Texts::same(Draft::normalized('Merhaba {{first_name}}', 'Konu', 'Gövde')),
        );
    }

    protected function tearDown(): void
    {
        // The data here is committed for real; leave nothing behind for the test classes that run in a transaction.
        $this->silent?->stop();
        if ($this->database !== null) {
            config(['database.connections.pgsql.host' => $this->database['host'], 'database.connections.pgsql.port' => $this->database['port']]);
        }
        DB::purge();
        DB::unprepared('drop trigger if exists fail_k2 on messages; drop function if exists fail_k2();');
        DB::statement('truncate provider_reconciliations, provider_calls, queue_job_errors, messages, jobs, failed_jobs, campaign_audiences, campaign_revisions, campaigns, recipient_events, recipients, demo_settings restart identity cascade');
        DB::table('channel_rate_limits')->delete();

        parent::tearDown();
    }

    public function test_metrics_agree_with_the_messages_and_the_provider_calls(): void
    {
        $this->provider->sends(self::K1_SMS, '429:2', 'accept')->sends(self::K2_SMS, '422')->sends(self::K1_EMAIL, '503', 'accept');
        $this->approve();
        $this->workUntilDelivered();

        $metrics = $this->getJson('/api/metrics')->assertOk()->json('data');

        foreach (['sms', 'email'] as $channel) {
            $expected = DB::table('messages')->where('channel', $channel)->groupBy('status')->selectRaw('status, count(*) as n')->pluck('n', 'status')->map(fn ($n): int => (int) $n);
            foreach (MessageStatus::cases() as $status) {
                $this->assertSame($expected[$status->value] ?? 0, $metrics['channels'][$channel]['messages'][$status->value], "{$channel} {$status->value}");
            }
            $this->assertSame((int) DB::table('messages')->where('channel', $channel)->sum('attempts'), $metrics['channels'][$channel]['attempts']);
            $this->assertSame(count(array_filter($this->provider->calls, fn (array $call): bool => $call['channel'] === $channel && $call['kind'] === 'send')), $metrics['channels'][$channel]['calls']['sends']);
        }

        $this->assertSame([1, 1, 2], [$metrics['channels']['sms']['messages']['sent'], $metrics['channels']['sms']['messages']['failed'], $metrics['channels']['email']['messages']['sent']]);
        $this->assertSame([1, 1, 0], [$metrics['channels']['sms']['calls']['rate_limited'], $metrics['channels']['sms']['calls']['permanent'], $metrics['channels']['email']['calls']['rate_limited']]);
        $this->assertSame([1, 1], [$metrics['channels']['email']['calls']['temporary'], $metrics['channels']['email']['retried_messages']]);
        $this->assertSame([0, 0, 0], [$metrics['delivery']['open_messages'], $metrics['delivery']['overdue_open_messages'], $metrics['queue']['jobs']]);

        // The finished campaign was compared with the provider's records: everything agrees.
        $this->assertSame([1, 1, 0, 3], [
            $metrics['reconciliation']['finished_campaigns'], $metrics['reconciliation']['checked_campaigns'],
            $metrics['reconciliation']['mismatches'], DB::table('provider_reconciliations')->value('provider_accepted'),
        ]);

        $delivery = $this->getJson("/api/campaigns/{$this->campaign->id}/delivery")->assertOk()->json('data');
        $this->assertSame([3, 1], [$delivery['channels']['sms']['calls'], $delivery['channels']['sms']['rate_limited']]);
        $this->assertSame([['sms', 'failed', 1]], array_map(fn (array $reason): array => [$reason['channel'], $reason['status'], $reason['count']], $delivery['reasons']));
        $this->assertStringContainsString('HTTP 422', $delivery['reasons'][0]['reason']);
        $this->assertSame([0, []], [$delivery['reconciliation']['mismatches'], $delivery['reconciliation']['issues']]);
    }

    public function test_the_call_rate_and_its_peak_come_from_the_recorded_calls(): void
    {
        $now = now()->toImmutable();
        $call = fn (float $secondsAgo, string $outcome = 'accepted'): array => [
            'channel' => 'sms', 'campaign_id' => null, 'message_id' => null, 'kind' => 'send', 'outcome' => $outcome,
            'http_status' => null, 'duration_ms' => 5, 'created_at' => $now->subMicroseconds((int) ($secondsAgo * 1_000_000))->format('Y-m-d H:i:s.uP'),
        ];
        // Three calls within one second two minutes ago (the peak), two in the last ten seconds, one an hour ago.
        DB::table('provider_calls')->insert([
            $call(120.9), $call(120.5), $call(120.0, 'rate_limited'), $call(5), $call(1), $call(3600, 'rate_limited'),
        ]);

        $calls = $this->getJson('/api/metrics')->assertOk()->json('data.channels.sms.calls');

        $this->assertSame([6, 2, 2, 0.2, 3, 1], [
            $calls['total'], $calls['rate_limited'], $calls['last_minute'], $calls['per_second_last_10s'],
            $calls['peak_per_second_last_5m'], $calls['rate_limited_last_5m'],
        ]);
    }

    public function test_readiness_is_ok_and_unhealthy_without_the_database(): void
    {
        $this->getJson('/api/health')->assertOk()->assertJsonPath('status', 'ok')
            ->assertJsonPath('checks.database.status', 'ok')->assertJsonPath('checks.queue.status', 'ok')->assertJsonPath('checks.delivery.status', 'ok');

        // The database refuses connections (a closed port).
        $this->pointDatabaseAt('127.0.0.1', 1);

        $this->getJson('/api/health')->assertStatus(503)->assertJsonPath('status', 'unhealthy')
            ->assertJsonPath('checks.database.status', 'fail')->assertJsonPath('checks.queue.status', 'unknown');
    }

    public function test_readiness_answers_within_its_time_limit_when_the_database_hangs(): void
    {
        // The database accepts the connection and never answers: without a time limit the check waits for the
        // driver's own (30 s), and the screen keeps showing the last answer meanwhile.
        $this->silent = new SilentServer;
        $this->pointDatabaseAt('127.0.0.1', $this->silent->port);
        $limit = (int) config('delivery.readiness_timeout_seconds');

        $started = microtime(true);
        $response = $this->getJson('/api/health');
        $elapsed = microtime(true) - $started;

        $response->assertStatus(503)->assertJsonPath('status', 'unhealthy')
            ->assertJsonPath('checks.database.status', 'fail')
            ->assertJsonPath('checks.database.message', "Veritabanı {$limit} sn içinde yanıt vermedi.")
            ->assertJsonPath('checks.queue.status', 'unknown');
        $this->assertGreaterThanOrEqual($limit, $elapsed);
        $this->assertLessThan($limit + 2, $elapsed, "the check took {$elapsed} s");
    }

    public function test_a_job_that_throws_on_every_run_is_seen_in_the_metrics_and_the_readiness_check(): void
    {
        $this->approve();
        // K2's SMS cannot be changed at all: every run of its job throws before any call.
        DB::unprepared(<<<'SQL'
            create function fail_k2() returns trigger language plpgsql as $$
            begin
                if new.address = '+9990000000002' then raise exception 'database unavailable (simulated)'; end if;
                return new;
            end $$;
            create trigger fail_k2 before update on messages for each row execute function fail_k2();
        SQL);
        $k2 = Message::query()->where('address', self::K2_SMS)->firstOrFail();

        // Its job keeps coming back after a backoff (5, 15, 30 s); the others are delivered.
        for ($round = 0; $round < 3; $round++) {
            $this->work();
            $this->travel(31)->seconds();
        }
        $this->work();

        $queue = $this->getJson('/api/metrics')->assertOk()->json('data.queue');
        $this->assertSame([1, 1, 1], [$queue['jobs'], $queue['erroring_jobs'], $queue['looping_jobs']]);
        $this->assertSame($k2->id, $queue['erroring'][0]['message_id']);
        $this->assertGreaterThanOrEqual(3, $queue['erroring'][0]['errors']);
        $this->assertStringContainsString('database unavailable (simulated)', $queue['erroring'][0]['last_error']);

        $health = $this->getJson('/api/health')->assertOk()->json();
        $this->assertSame(['degraded', 'warn'], [$health['status'], $health['checks']['delivery']['status']]);
        $this->assertSame(1, $health['checks']['delivery']['looping_jobs']);
        $this->assertStringContainsString('kuyrukta dönüyor', $health['checks']['delivery']['problems'][0]);

        // The database recovers: the next run that ends without an exception clears it.
        DB::unprepared('drop trigger fail_k2 on messages');
        $this->travel(31)->seconds();
        $this->workUntilDelivered();

        $this->assertSame(MessageStatus::Sent, $k2->refresh()->status);
        $this->assertSame(0, DB::table('queue_job_errors')->count());
        $this->getJson('/api/health')->assertOk()->assertJsonPath('status', 'ok');
    }

    public function test_messages_open_after_their_deadline_and_a_waiting_queue_are_seen_until_a_worker_ends_them(): void
    {
        $this->approve();

        // No worker runs for 61 minutes.
        $this->travel(61)->minutes();

        $metrics = $this->getJson('/api/metrics')->assertOk()->json('data');
        $this->assertSame([4, 4, 60], [$metrics['delivery']['open_messages'], $metrics['delivery']['overdue_open_messages'], $metrics['delivery']['deadline_minutes']]);
        $this->assertSame([61, 'queued'], [$metrics['delivery']['overdue'][0]['open_minutes'], $metrics['delivery']['overdue'][0]['status']]);
        $this->assertSame([4, 61 * 60], [$metrics['queue']['ready'], $metrics['queue']['oldest_ready_seconds']]);

        $health = $this->getJson('/api/health')->assertOk()->json();
        $this->assertSame(['degraded', 'warn', 'warn'], [$health['status'], $health['checks']['queue']['status'], $health['checks']['delivery']['status']]);
        $this->assertSame(4, $health['checks']['delivery']['overdue_open_messages']);

        // A worker comes back: MessageSender ends them, past their deadline, without calling the provider.
        $this->work();

        $this->assertSame([], $this->provider->calls);
        $this->getJson('/api/health')->assertOk()->assertJsonPath('status', 'ok');
        $this->assertSame(0, $this->getJson('/api/metrics')->json('data.delivery.overdue_open_messages'));
    }

    public function test_a_difference_from_the_provider_records_is_reported_and_nothing_local_changes(): void
    {
        $this->provider->sends(self::K2_SMS, '422');
        $this->approve();
        $this->workUntilDelivered();
        $k1 = Message::query()->where('address', self::K1_SMS)->firstOrFail();
        $k2 = Message::query()->where('address', self::K2_SMS)->firstOrFail();

        $this->assertSame(0, $this->getJson("/api/campaigns/{$this->campaign->id}/delivery")->json('data.reconciliation.mismatches'));

        // The provider's records change: K1's SMS is gone and K2's, which we recorded as failed, was accepted.
        $record = $this->provider->accepted[$k1->idempotency_key];
        unset($this->provider->accepted[$k1->idempotency_key]);
        $this->provider->accepted[$k2->idempotency_key] = ['id' => 'msg_late', 'to' => self::K2_SMS] + $record;

        // The stored comparison is asked again once it is old enough.
        $this->travel((int) config('delivery.reconcile_after_seconds') + 1)->seconds();
        $reconciliation = $this->getJson("/api/campaigns/{$this->campaign->id}/delivery")->assertOk()->json('data.reconciliation');

        $this->assertSame(2, $reconciliation['mismatches']);
        $this->assertEqualsCanonicalizing([
            ['sent_not_found', $k1->id, null],
            ['accepted_but_failed', $k2->id, 'msg_late'],
        ], array_map(fn (array $issue): array => [$issue['type'], $issue['message_id'], $issue['provider_message_id']], $reconciliation['issues']));

        $metrics = $this->getJson('/api/metrics')->assertOk()->json('data.reconciliation');
        $this->assertSame([2, 1], [$metrics['mismatches'], $metrics['campaigns_with_mismatches']]);
        $this->assertSame($this->campaign->id, $metrics['issues'][0]['campaign_id']);

        // Only reported: final statuses never change.
        $this->assertSame([MessageStatus::Sent, MessageStatus::Failed], [$k1->refresh()->status, $k2->refresh()->status]);
    }

    public function test_a_provider_that_cannot_be_asked_leaves_the_comparison_unknown_not_clean(): void
    {
        $this->approve();
        $this->workUntilDelivered();
        // The provider stops answering.
        $this->provider->listings('timeout');

        $reconciliation = $this->getJson("/api/campaigns/{$this->campaign->id}/delivery")->assertOk()->json('data.reconciliation');

        $this->assertSame([null, null], [$reconciliation['mismatches'], $reconciliation['provider_accepted']]);
        $this->assertStringContainsString('Provider', (string) $reconciliation['error']);
        $metrics = $this->getJson('/api/metrics')->json('data.reconciliation');
        $this->assertSame([0, 1, 0], [$metrics['checked_campaigns'], $metrics['failed_checks'], $metrics['mismatches']]);
    }

    public function test_a_429_on_the_provider_list_pauses_the_channel_for_its_retry_after(): void
    {
        $this->approve();
        $this->workUntilDelivered();
        $this->provider->listings('429:120');

        $reconciliation = $this->getJson("/api/campaigns/{$this->campaign->id}/delivery")->assertOk()->json('data.reconciliation');

        $this->assertNull($reconciliation['mismatches']);
        $this->assertStringContainsString('429', (string) $reconciliation['error']);
        // The whole SMS channel waits as the provider asked, like after a 429 on a send (DECISIONS.md §18).
        $pausedUntil = (int) DB::table('channel_rate_limits')->where('channel', 'sms')->value('paused_until_us');
        $this->assertSame((int) now()->getPreciseTimestamp(6) + 120_000_000, $pausedUntil);

        // The comparison is due again after 30 s, but the provider is not asked before the 120 s have passed.
        $this->travel((int) config('delivery.reconcile_retry_seconds') + 1)->seconds();
        $before = $this->listCalls();
        $this->assertNull($this->getJson("/api/campaigns/{$this->campaign->id}/delivery")->json('data.reconciliation.mismatches'));
        $this->assertSame($before, $this->listCalls());

        $this->travelTo(CarbonImmutable::createFromTimestampUTC(intdiv($pausedUntil, 1_000_000) + 1));
        $this->assertSame(0, $this->getJson("/api/campaigns/{$this->campaign->id}/delivery")->json('data.reconciliation.mismatches'));
        $this->assertSame($before + 2, $this->listCalls());
    }

    /**
     * @param  \Closure(list<array<string, mixed>>): mixed  $broken
     */
    #[DataProvider('brokenLists')]
    public function test_a_broken_provider_list_leaves_the_comparison_not_done_rather_than_wrong(\Closure $broken, string $reason): void
    {
        $this->approve();
        $this->workUntilDelivered();
        $this->provider->listings($broken);

        $reconciliation = $this->getJson("/api/campaigns/{$this->campaign->id}/delivery")->assertOk()->json('data.reconciliation');

        $this->assertSame([null, null, []], [$reconciliation['mismatches'], $reconciliation['provider_accepted'], $reconciliation['issues']]);
        $this->assertStringContainsString($reason, (string) $reconciliation['error']);
        $metrics = $this->getJson('/api/metrics')->json('data.reconciliation');
        $this->assertSame([0, 1, 0], [$metrics['checked_campaigns'], $metrics['failed_checks'], $metrics['mismatches']]);

        // A whole list later makes the comparison: everything agrees.
        $this->travel((int) config('delivery.reconcile_retry_seconds') + 1)->seconds();
        $this->assertSame(0, $this->getJson("/api/campaigns/{$this->campaign->id}/delivery")->json('data.reconciliation.mismatches'));
    }

    /**
     * Each list holds the campaign's real SMS records, with one of them broken.
     *
     * @return array<string, array{\Closure(list<array<string, mixed>>): mixed, string}>
     */
    public static function brokenLists(): array
    {
        $first = fn (\Closure $change): \Closure => function (array $records) use ($change): array {
            $records[0] = $change($records[0]);

            return ['data' => $records];
        };

        return [
            'a record without the provider id' => [$first(fn (array $record): array => array_diff_key($record, ['id' => true])), '1. kayıtta mesaj kimliği'],
            'a record with an empty id' => [$first(fn (array $record): array => ['id' => ''] + $record), '1. kayıtta mesaj kimliği'],
            'a record without the idempotency key' => [$first(fn (array $record): array => array_diff_key($record, ['idempotency_key' => true])), '1. kayıtta idempotency anahtarı'],
            'a record that is not an object' => [$first(fn (array $record): string => 'msg'), '1. kayıt okunamadı'],
            'a record of another channel' => [$first(fn (array $record): array => ['channel' => 'email'] + $record), '1. kayıt başka bir kanala'],
            'a record of another campaign' => [$first(fn (array $record): array => ['campaign_id' => '999'] + $record), '1. kayıt başka bir kampanyaya'],
            'the same key twice' => [fn (array $records): array => ['data' => [...$records, ['id' => 'msg_again'] + $records[0]]], 'aynı idempotency anahtarı iki kez'],
            'data that is not a list' => [fn (array $records): array => ['data' => ['first' => $records[0]]], 'liste değil'],
        ];
    }

    private function listCalls(): int
    {
        return DB::table('provider_calls')->where('kind', 'list')->count();
    }

    private function pointDatabaseAt(string $host, int $port): void
    {
        $this->database ??= ['host' => config('database.connections.pgsql.host'), 'port' => config('database.connections.pgsql.port')];
        config(['database.connections.pgsql.host' => $host, 'database.connections.pgsql.port' => $port]);
        DB::purge();
    }

    private function approve(): void
    {
        $version = $this->getJson("/api/campaigns/{$this->campaign->id}")->json('data.audience.version');
        $this->postJson("/api/campaigns/{$this->campaign->id}/approval", ['revision' => 1, 'audience_version' => $version])->assertOk();
    }
}

<?php

namespace Tests\Feature;

use App\Audience\SegmentRule;
use App\Campaigns\CampaignReview;
use App\Delivery\ChannelRateLimiter;
use App\Delivery\MessageSender;
use App\Enums\MessageStatus;
use App\Generation\Draft;
use App\Models\Campaign;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Database\Seeders\ReferenceAudienceSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\Support\ExampleBrief;
use Tests\Support\FakeProvider;
use Tests\Support\Race;
use Tests\Support\RunsQueue;
use Tests\Support\Texts;
use Tests\TestCase;

/**
 * Delivery when runs overlap or the database fails mid-run (DECISIONS.md §18), on committed data: two worker
 * processes with their own sessions, and real database errors, which would abort a test wrapped in a transaction.
 * The reference campaign is approved: SMS to K1 (+…01) and K2 (+…02), email to K1 and K3.
 */
class DeliveryConcurrencyTest extends TestCase
{
    use DatabaseTruncation;
    use RunsQueue;

    private const string K1_SMS = '+9990000000001';

    private const string K2_SMS = '+9990000000002';

    private FakeProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:30:00', 'UTC'));
        $this->seed(ReferenceAudienceSeeder::class);
        $this->provider = FakeProvider::install();
        $campaign = app(CampaignReview::class)->create(
            'Örnek brief',
            SegmentRule::fromArray(ExampleBrief::rule()),
            Texts::same(Draft::normalized('Merhaba {{first_name}}', 'Konu', 'Gövde')),
        );
        $this->approve($campaign);
    }

    protected function tearDown(): void
    {
        // The data here is committed for real; leave nothing behind for the test classes that run in a transaction.
        DB::unprepared('drop trigger if exists fail_sent on messages; drop function if exists fail_sent(); drop sequence if exists fail_sent_once;');
        DB::statement('truncate provider_reconciliations, provider_calls, queue_job_errors, messages, jobs, failed_jobs, campaign_audiences, campaign_revisions, campaigns, recipient_events, recipients, demo_settings restart identity cascade');
        DB::table('channel_rate_limits')->delete();

        parent::tearDown();
    }

    public function test_two_workers_running_the_same_message_at_once_make_one_call(): void
    {
        $message = Message::query()->where('address', self::K1_SMS)->firstOrFail();
        $run = function () use ($message): array {
            $again = app(MessageSender::class)->attempt($message->id);

            return ['calls' => count($this->provider->calls), 'again' => $again];
        };

        $race = Race::atQuery(Race::MESSAGE_CLAIM_QUERY, [$run, $run]);

        $this->assertTrue($race['raced'], 'both runs were about to claim the attempt at the same time');
        $this->assertSame(1, array_sum(array_column($race['results'], 'calls')), 'one call between them');
        // The loser may encounter a held lock, a newer attempt or the already finished message; never another call.
        foreach ($race['results'] as $result) {
            $this->assertContains($result['again'], [null, 1, (int) config('queue.connections.database.retry_after')]);
        }
        $this->assertSame([MessageStatus::Sent, 1], [$message->refresh()->status, $message->attempts]);
    }

    public function test_a_worker_waiting_for_its_slot_does_not_call_once_another_workers_call_got_a_429(): void
    {
        // Two calls a second: the second slot is 525 ms after the first, so its worker clearly waits for it.
        config(['delivery.rate_limit_per_second' => 2]);
        $interval = app(ChannelRateLimiter::class)->intervalUs();
        DB::table('channel_rate_limits')->upsert([['channel' => 'sms', 'next_slot_us' => 0]], ['channel'], ['next_slot_us']);
        [$k1, $k2] = Message::query()->where('channel', 'sms')->orderBy('id')->get()->all();

        // Whichever worker gets the first slot calls at once. The provider answers 429 (Retry-After: 5), but only
        // once the other worker has taken the next slot and is sleeping until it comes.
        $otherSlotTaken = function () use ($interval): void {
            $first = (int) now()->getPreciseTimestamp(6);
            $giveUpAt = microtime(true) + 5;
            while ((int) DB::table('channel_rate_limits')->where('channel', 'sms')->value('next_slot_us') <= $first + $interval) {
                if (microtime(true) > $giveUpAt) {
                    throw new RuntimeException('the other worker never took its slot');
                }
                usleep(5_000);
            }
        };
        $this->provider->sends(self::K1_SMS, '429:5')->sends(self::K2_SMS, '429:5')
            ->during(self::K1_SMS, $otherSlotTaken)->during(self::K2_SMS, $otherSlotTaken);
        $run = fn (Message $message): \Closure => function () use ($message): array {
            $started = microtime(true);
            $again = app(MessageSender::class)->attempt($message->id);

            return ['id' => $message->id, 'calls' => count($this->provider->calls), 'again' => $again, 'ms' => (int) ((microtime(true) - $started) * 1000)];
        };

        // Both workers start together: each waits for the channel's row, then takes a slot.
        $race = Race::run("select channel from channel_rate_limits where channel = 'sms' for update", [], [$run($k1), $run($k2)]);

        $this->assertTrue($race['raced'], 'both workers were taking a slot at the same time');
        $this->assertSame(1, array_sum(array_column($race['results'], 'calls')), 'one call: none from the waiting worker during the pause');
        // The waiting worker slept until its slot, then found the channel paused: no call, no attempt counted, and
        // its message waits the full Retry-After.
        [$caller, $waiter] = $race['results'][0]['calls'] === 1 ? $race['results'] : array_reverse($race['results']);
        $this->assertSame([1, 5], [$caller['calls'], $caller['again']], 'the first worker called and got the 429');
        $this->assertGreaterThanOrEqual(400, $waiter['ms'], 'it really waited for its slot');
        $this->assertSame(5, $waiter['again']);
        $waiting = Message::query()->whereKey($waiter['id'])->firstOrFail();
        $this->assertSame([MessageStatus::Queued, 0], [$waiting->status, $waiting->attempts]);
        $this->assertTrue($waiting->next_attempt_at?->greaterThanOrEqualTo(now()->addSeconds(5)));
    }

    public function test_two_workers_after_eight_rate_limits_still_claim_only_one_send(): void
    {
        $message = Message::query()->where('address', self::K1_SMS)->firstOrFail();
        $message->forceFill(['status' => MessageStatus::Retrying, 'attempts' => 8, 'rate_limited_attempts' => 8])->save();
        $run = function () use ($message): array {
            $again = app(MessageSender::class)->attempt($message->id);

            return ['calls' => count($this->provider->calls), 'again' => $again];
        };
        $race = Race::atQuery(Race::MESSAGE_CLAIM_QUERY, [$run, $run]);

        $this->assertTrue($race['raced']);
        $this->assertSame(1, array_sum(array_column($race['results'], 'calls')));
        $message->refresh();
        $this->assertSame([MessageStatus::Sent, 9, 8, 1], [$message->status, $message->attempts, $message->rate_limited_attempts, $message->countedAttempts()]);
    }

    public function test_an_old_workers_late_429_cannot_refund_a_newer_attempt(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $message = Message::query()->where('address', self::K1_SMS)->firstOrFail();
        $this->provider->sends(self::K1_SMS, '429:1', '503');
        $this->provider->during(self::K1_SMS, function () use ($message): void {
            $this->travel((int) config('queue.connections.database.retry_after'))->seconds();
            // The original run is stale; another run claims attempt 2 before its 429 finally arrives.
            app(MessageSender::class)->attempt($message->id);
        });

        $this->assertSame((int) config('queue.connections.database.retry_after'), app(MessageSender::class)->attempt($message->id));

        $message->refresh();
        $this->assertSame([MessageStatus::Retrying, 2, 0, 2], [$message->status, $message->attempts, $message->rate_limited_attempts, $message->countedAttempts()]);
        $this->assertStringContainsString('503', (string) $message->last_error);
        $this->assertCount(2, $this->provider->callsTo(self::K1_SMS));
    }

    public function test_a_database_error_while_ending_a_message_keeps_its_job_until_the_database_recovers(): void
    {
        Sleep::fake(syncWithCarbon: true);
        // Recording "sent" fails once for K1's SMS (a short outage). For K2's SMS no final state can be recorded at
        // all, neither "sent" nor the "unknown" or "failed" that would end its job (a long outage).
        DB::unprepared(<<<'SQL'
            create sequence fail_sent_once;
            create function fail_sent() returns trigger language plpgsql as $$
            begin
                if (new.address = '+9990000000002' and new.status in ('sent', 'unknown', 'failed'))
                        or (new.address = '+9990000000001' and new.status = 'sent' and nextval('fail_sent_once') = 1) then
                    raise exception 'database unavailable (simulated)';
                end if;
                return new;
            end $$;
            create trigger fail_sent before update on messages for each row execute function fail_sent();
        SQL);
        $k2 = Message::query()->where('address', self::K2_SMS)->firstOrFail();

        // Twenty minutes of outage. K2's job keeps coming back: it never leaves the queue while its message is open,
        // and the message never shows a result nobody could record.
        for ($minute = 0; $minute < 40; $minute++) {
            $this->work();
            $open = Message::query()->whereNotIn('status', MessageStatus::finalValues())->orderBy('id')->pluck('id')->all();
            $this->assertSame($open, $this->queuedMessageIds(), 'every open message still has its job in the queue');
            $this->assertContains($k2->id, $open);
            $this->travel(31)->seconds();
        }
        $this->assertSame([$k2->id], $this->queuedMessageIds(), 'the others are done; K2 is still waiting');
        $this->assertSame(MessageStatus::Sending, $k2->refresh()->status);
        $this->assertSame((int) config('delivery.max_attempts'), $k2->attempts, 'never more than the allowed calls');

        // The database recovers: the next run records what the provider says.
        DB::unprepared('drop trigger fail_sent on messages');
        $this->workUntilDelivered();

        $k1 = Message::query()->where('address', self::K1_SMS)->firstOrFail();
        $this->assertSame([MessageStatus::Sent, 2], [$k1->status, $k1->attempts]);
        $k2->refresh();
        $this->assertSame([MessageStatus::Sent, (int) config('delivery.max_attempts')], [$k2->status, $k2->attempts]);
        $this->assertSame($this->provider->accepted[$k2->idempotency_key]['id'], $k2->provider_message_id);
        $this->assertCount(4, $this->provider->accepted, 'every message accepted exactly once');
        $this->assertSame(['send', 'send'], array_column($this->provider->callsTo(self::K1_SMS), 'kind'));
        $this->assertSame([0, 0], [DB::table('jobs')->count(), DB::table('failed_jobs')->count()], 'nothing left waiting, no job given up');
    }

    /**
     * The messages whose SendMessage job is in the queue, waiting or running.
     *
     * @return list<int>
     */
    private function queuedMessageIds(): array
    {
        return array_values(DB::table('jobs')->orderBy('id')->pluck('payload')
            ->map(fn (string $payload): int => unserialize(json_decode($payload, true)['data']['command'])->messageId)
            ->all());
    }

    private function approve(Campaign $campaign): void
    {
        $version = $this->getJson("/api/campaigns/{$campaign->id}")->json('data.audience.version');
        $this->postJson("/api/campaigns/{$campaign->id}/approval", ['revision' => 1, 'audience_version' => $version])->assertOk();
    }
}

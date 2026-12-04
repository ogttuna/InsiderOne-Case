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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ExampleBrief;
use Tests\Support\FakeProvider;
use Tests\Support\RunsQueue;
use Tests\Support\Texts;
use Tests\TestCase;

/**
 * Scheduled sending (DECISIONS.md §24) on the reference dataset, with the clock under the test's control and the
 * provider faked in-process. The example rule reaches K1 and K2 by SMS and K1 and K3 by email: four messages.
 *
 * "Now" is 2026-12-01 15:30 UTC; the delivery is scheduled for 2026-12-02 09:00 in Istanbul (06:00 UTC).
 */
class ScheduledDeliveryTest extends TestCase
{
    use RefreshDatabase;
    use RunsQueue;

    private const string NOW = '2026-12-01 15:30:00';

    private const string SCHEDULED = '2026-12-02T09:00:00+03:00';

    private const string SCHEDULED_UTC = '2026-12-02T06:00:00+00:00';

    private FakeProvider $provider;

    private Campaign $campaign;

    private CarbonImmutable $at;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse(self::NOW, 'UTC'));
        Sleep::fake(syncWithCarbon: true);
        $this->seed(ReferenceAudienceSeeder::class);
        $this->provider = FakeProvider::install();
        $this->campaign = app(CampaignReview::class)->create(
            'Örnek brief',
            SegmentRule::fromArray(ExampleBrief::rule()),
            Texts::same(Draft::normalized('Merhaba {{first_name}}', 'Konu', 'Gövde')),
        );
        $this->at = CarbonImmutable::parse(self::SCHEDULED_UTC);
    }

    public function test_nothing_is_sent_before_the_scheduled_time_and_sending_starts_when_it_comes(): void
    {
        $approved = $this->approve(self::SCHEDULED)->assertOk();

        // Stored as an absolute time; the plan is in the database: campaign, messages and delayed jobs.
        $this->assertSame([self::SCHEDULED_UTC, 'approved'], [$approved->json('data.scheduled_for'), $approved->json('data.status')]);
        $this->assertSame(4, Message::query()->where('status', 'queued')->where('not_before', $this->at)->count());
        $this->assertSame([$this->at->getTimestamp()], DB::table('jobs')->distinct()->pluck('available_at')->map(fn ($t): int => (int) $t)->all());
        $this->assertSame(4, DB::table('jobs')->count());

        // The dashboard shows the plan; the deadline counts from the scheduled time.
        $delivery = $this->delivery();
        $this->assertSame(['scheduled', 4, 4, self::SCHEDULED_UTC, '2026-12-02T07:00:00+00:00'], [
            $delivery['state'], $delivery['total'], $delivery['pending'], $delivery['starts_at'], $delivery['deadline_at'],
        ]);

        // The queue holds the jobs back.
        $this->assertSame(0, $this->work());

        // Even a job that runs early (its delay lost, run by hand) calls nobody: it goes back to wait for the time.
        DB::table('jobs')->update(['available_at' => now()->getTimestamp()]);
        $this->assertSame(4, $this->work());
        $this->assertSame([], $this->provider->calls);
        $this->assertSame(4, Message::query()->where('status', 'queued')->where('attempts', 0)->count());
        $this->assertSame([$this->at->getTimestamp()], DB::table('jobs')->distinct()->pluck('available_at')->map(fn ($t): int => (int) $t)->all());

        // A second before the time: still nothing.
        $this->travelTo($this->at->subSecond());
        $this->assertSame(0, $this->work());
        $this->assertSame([], $this->provider->calls);
        $this->assertSame('scheduled', $this->delivery()['state']);

        // The time comes: every message is sent, none earlier than the time.
        $this->travelTo($this->at);
        $this->workUntilDelivered();
        $this->assertSame(4, Message::query()->where('status', 'sent')->count());
        $this->assertCount(4, $this->provider->calls);
        foreach ($this->provider->calls as $call) {
            $this->assertGreaterThanOrEqual((int) $this->at->getPreciseTimestamp(6), $call['clock'], 'no call before the time');
        }
        $this->assertSame('done', $this->delivery()['state']);
    }

    public function test_a_delivery_waiting_for_its_time_is_never_late_and_its_deadline_starts_at_that_time(): void
    {
        $this->approve(self::SCHEDULED)->assertOk();

        // Fourteen hours after the approval, a minute before the time: far past an hour, yet nothing is overdue.
        $this->travelTo($this->at->subMinute());
        $metrics = $this->getJson('/api/metrics')->assertOk()->json('data');
        $this->assertSame([4, 0], [$metrics['delivery']['open_messages'], $metrics['delivery']['overdue_open_messages']]);
        // Its jobs are delayed, not waiting in line: the queue is not stalled.
        $this->assertSame([0, 4], [$metrics['queue']['ready'], $metrics['queue']['delayed']]);
        $this->getJson('/api/health')->assertOk()->assertJsonPath('checks.queue.status', 'ok');
        $this->getJson('/api/health')->assertOk()->assertJsonPath('checks.delivery.status', 'ok');
        $this->assertSame('scheduled', $this->delivery()['state']);

        // Fifty minutes after the time (and long after the approval) it is still within its hour: sent, not expired.
        $this->travelTo($this->at->addMinutes(50));
        $this->workUntilDelivered();
        $this->assertSame(4, Message::query()->where('status', 'sent')->count());
    }

    public function test_a_scheduled_delivery_still_unsent_an_hour_after_its_time_expires(): void
    {
        $this->approve(self::SCHEDULED)->assertOk();

        // The workers were down from the scheduled time on: an hour later the messages are overdue, and expire.
        $this->travelTo($this->at->addMinutes((int) config('delivery.job_deadline_minutes') + 1));
        $metrics = $this->getJson('/api/metrics')->assertOk()->json('data');
        $this->assertSame(4, $metrics['delivery']['overdue_open_messages']);
        $this->assertSame(61, $metrics['delivery']['overdue'][0]['open_minutes']);

        $this->work();
        $this->assertSame(['Gönderim süresi doldu.'], Message::query()->where('status', 'failed')->distinct()->pluck('last_error')->all());
        $this->assertSame([], $this->provider->calls);
    }

    public function test_consent_and_address_are_checked_when_the_time_comes_and_nobody_is_added(): void
    {
        $this->approve(self::SCHEDULED)->assertOk();

        // Between the approval and the scheduled time: K1 withdraws SMS consent, K3 changes her address, and K5 moves
        // to İstanbul and could now match. She was not approved, so she gets nothing.
        DB::table('recipients')->where('external_ref', 'ref-K1')->update(['sms_consent' => false]);
        DB::table('recipients')->where('external_ref', 'ref-K3')->update(['email' => 'zeynep@example.com']);
        DB::table('recipients')->where('external_ref', 'ref-K5')->update(['city' => 'İstanbul']);

        $this->travelTo($this->at);
        $this->workUntilDelivered();

        $this->assertSame([
            ['+9990000000001', 'skipped', 'consent_withdrawn'],
            ['k1@example.com', 'sent', null],
            ['+9990000000002', 'sent', null],
            ['k3@example.com', 'skipped', 'address_changed'],
        ], Message::query()->orderBy('id')->get()->map(fn (Message $m): array => [$m->address, $m->status->value, $m->skip_reason])->all());
        $this->assertEqualsCanonicalizing(['+9990000000002', 'k1@example.com'], array_column($this->provider->calls, 'to'));
    }

    public function test_an_approval_without_a_time_starts_at_once_as_before(): void
    {
        $approved = $this->approve(null)->assertOk();

        $this->assertNull($approved->json('data.scheduled_for'));
        $this->assertSame(4, Message::query()->where('not_before', now())->count());
        $this->assertSame([now()->getTimestamp()], DB::table('jobs')->distinct()->pluck('available_at')->map(fn ($t): int => (int) $t)->all());
        $delivery = $this->delivery();
        $this->assertSame(['sending', '2026-12-01T15:30:00+00:00', '2026-12-01T16:30:00+00:00'], [$delivery['state'], $delivery['starts_at'], $delivery['deadline_at']]);

        $this->workUntilDelivered();
        $this->assertSame(4, Message::query()->where('status', 'sent')->count());
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function badTimes(): array
    {
        return [
            'no zone: whose clock?' => ['2026-12-02T09:00', 'saat dilimiyle birlikte'],
            'not a time' => ['yarın sabah', 'saat dilimiyle birlikte'],
            'not a string' => [1_764_655_200, 'saat dilimiyle birlikte'],
            'in the past' => ['2026-12-01T15:00:00Z', 'en az 1 dakika ileride'],
            'under a minute ahead' => ['2026-12-01T15:30:59Z', 'en az 1 dakika ileride'],
            'over 30 days ahead' => ['2026-12-31T15:30:01Z', 'en fazla 30 gün ileride'],
        ];
    }

    #[DataProvider('badTimes')]
    public function test_a_time_without_a_zone_or_outside_one_minute_to_30_days_ahead_is_refused(mixed $time, string $message): void
    {
        $this->approve($time)->assertStatus(422)->assertJsonPath('errors.scheduled_for.0', fn (string $text): bool => str_contains($text, $message));

        $this->assertFalse($this->campaign->refresh()->isApproved());
        $this->assertSame([0, 0], [Message::query()->count(), DB::table('jobs')->count()]);
    }

    public function test_the_limits_themselves_are_accepted(): void
    {
        $this->approve('2026-12-31T18:30:00+03:00')->assertOk()->assertJsonPath('data.scheduled_for', '2026-12-31T15:30:00+00:00');

        $other = app(CampaignReview::class)->create('İkinci', SegmentRule::fromArray(ExampleBrief::rule()), Texts::same(Draft::normalized('Selam', 'Konu', 'Gövde')));
        $this->approve('2026-12-01T15:31:00Z', $other)->assertOk()->assertJsonPath('data.scheduled_for', '2026-12-01T15:31:00+00:00');
    }

    public function test_a_schedule_cancelled_before_its_time_never_sends_anything(): void
    {
        $this->approve(self::SCHEDULED)->assertOk();

        $this->travelTo($this->at->subMinute());
        $cancelled = $this->cancel()->assertOk();

        $this->assertSame(['cancelled', 4, 0], [$cancelled->json('data.state'), $cancelled->json('data.total'), $cancelled->json('data.pending')]);
        $this->assertSame(4, $cancelled->json('data.channels.sms.skipped') + $cancelled->json('data.channels.email.skipped'));
        $this->assertSame(['schedule_cancelled'], Message::query()->distinct()->pluck('skip_reason')->all());
        $this->assertNotNull($this->campaign->refresh()->schedule_cancelled_at);
        $this->assertTrue($this->campaign->isApproved(), 'the approval stands; only its delivery was cancelled');

        // Asking again (an answer that was lost) changes nothing and says so.
        $this->cancel()->assertOk()->assertJsonPath('data.state', 'cancelled');

        // The jobs still run at the time: they find their messages final and leave.
        $this->travelTo($this->at);
        $this->workUntilDelivered();
        $this->assertSame([], $this->provider->calls);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(4, Message::query()->where('status', 'skipped')->count());
    }

    public function test_a_schedule_is_not_cancelled_once_its_time_has_come(): void
    {
        $this->approve(self::SCHEDULED)->assertOk();

        $this->travelTo($this->at);
        $this->cancel()->assertStatus(409)->assertJsonPath('code', 'sending_started')->assertJsonPath('campaign.schedule_cancelled_at', null);

        $this->assertSame(4, Message::query()->where('status', 'queued')->count());
        $this->workUntilDelivered();
        $this->assertSame(4, Message::query()->where('status', 'sent')->count());
    }

    public function test_a_schedule_is_cancelled_whole_or_not_at_all(): void
    {
        $this->approve(self::SCHEDULED)->assertOk();
        // A worker whose clock ran ahead already claimed one message.
        $claimed = Message::query()->orderBy('id')->firstOrFail();
        $claimed->forceFill(['status' => MessageStatus::Sending, 'attempts' => 1])->save();

        $this->travelTo($this->at->subMinutes(5));
        $this->cancel()->assertStatus(409)->assertJsonPath('code', 'sending_started');

        // Nothing was cancelled: not even the three messages nobody had touched.
        $this->assertSame(3, Message::query()->where('status', 'queued')->whereNull('skip_reason')->count());
        $this->assertNull($this->campaign->refresh()->schedule_cancelled_at);
    }

    public function test_only_a_scheduled_delivery_can_be_cancelled(): void
    {
        // A draft has no delivery; an approval without a time started at once.
        $this->cancel()->assertStatus(409)->assertJsonPath('code', 'not_scheduled');

        $this->approve(null)->assertOk();
        $this->cancel()->assertStatus(409)->assertJsonPath('code', 'not_scheduled');
        $this->assertSame(0, Message::query()->where('status', 'skipped')->count());
    }

    /**
     * @return TestResponse<Response>
     */
    private function approve(mixed $scheduledFor, ?Campaign $campaign = null): TestResponse
    {
        $campaign ??= $this->campaign;
        $version = $this->getJson("/api/campaigns/{$campaign->id}")->json('data.audience.version');

        return $this->postJson("/api/campaigns/{$campaign->id}/approval", [
            'revision' => 1,
            'audience_version' => $version,
            'scheduled_for' => $scheduledFor,
        ]);
    }

    /**
     * @return TestResponse<Response>
     */
    private function cancel(): TestResponse
    {
        return $this->postJson("/api/campaigns/{$this->campaign->id}/schedule-cancellation", []);
    }

    /**
     * @return array<string, mixed>
     */
    private function delivery(): array
    {
        return $this->getJson("/api/campaigns/{$this->campaign->id}/delivery")->assertOk()->json('data');
    }
}

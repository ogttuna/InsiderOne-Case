<?php

namespace Tests\Feature;

use App\Audience\SegmentRule;
use App\Campaigns\CampaignRejected;
use App\Campaigns\CampaignReview;
use App\Delivery\MessageSender;
use App\Enums\MessageStatus;
use App\Generation\Draft;
use App\Models\Campaign;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Database\Seeders\ReferenceAudienceSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\Support\ExampleBrief;
use Tests\Support\FakeProvider;
use Tests\Support\Race;
use Tests\Support\Texts;
use Tests\TestCase;

/**
 * Cancelling a scheduled delivery at the moment a worker starts it (DECISIONS.md §24), on committed data with two
 * processes. The time checks alone keep them apart only while the clocks agree; here the cancelling side's clock is
 * a second behind, so both pass their time check and race for the same message row. Whatever the order, the outcome
 * is one of two: cancelled with no call, or sent with the cancellation refused. Never both.
 */
class ScheduleCancellationRaceTest extends TestCase
{
    use DatabaseTruncation;

    private const string AT = '2026-12-02 06:00:00';

    private FakeProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:30:00', 'UTC'));
        $this->seed(ReferenceAudienceSeeder::class);
        $this->provider = FakeProvider::install();
    }

    protected function tearDown(): void
    {
        DB::statement('truncate provider_reconciliations, provider_calls, queue_job_errors, messages, jobs, failed_jobs, campaign_audiences, campaign_revisions, campaigns, recipient_events, recipients, demo_settings restart identity cascade');
        DB::table('channel_rate_limits')->delete();

        parent::tearDown();
    }

    public function test_a_cancellation_and_a_worker_at_the_scheduled_time_never_both_win(): void
    {
        // A few rounds: which side wins is up to the database; neither outcome may break the rule.
        for ($round = 0; $round < 4; $round++) {
            $campaign = $this->scheduledCampaign();
            // Every round starts with free call slots: the frozen clock would otherwise leave the next slot ahead.
            DB::table('channel_rate_limits')->update(['next_slot_us' => 0, 'paused_until_us' => 0]);
            $message = Message::query()->where('campaign_id', $campaign->id)->orderBy('id')->firstOrFail();
            $at = CarbonImmutable::parse(self::AT, 'UTC');

            $cancel = function () use ($campaign, $at): array {
                $this->travelTo($at->subSecond());
                try {
                    app(CampaignReview::class)->cancelSchedule($campaign);

                    return ['cancelled' => true];
                } catch (CampaignRejected $rejected) {
                    return ['cancelled' => false, 'code' => $rejected->reason];
                }
            };
            $work = function () use ($message, $at): array {
                $this->travelTo($at);
                app(MessageSender::class)->attempt($message->id);

                return ['calls' => count($this->provider->calls)];
            };

            $race = Race::run('select id from messages where id = ? for update', [$message->id], [$cancel, $work]);

            $this->assertTrue($race['raced'], 'both sides were waiting for the message row at the same time');
            [$cancelled, $worked] = $race['results'];
            $campaign->refresh();
            $statuses = Message::query()->where('campaign_id', $campaign->id)->orderBy('id')->pluck('status')->map(fn (MessageStatus $s): string => $s->value)->all();

            if ($cancelled['cancelled']) {
                // The cancellation came first: the worker's claim found the message final and called nobody.
                $this->assertSame([0, 0], [$worked['calls'], $this->callsFor($message)], 'no call for a cancelled delivery');
                $this->assertSame(['skipped', 'skipped', 'skipped', 'skipped'], $statuses);
                $this->assertNotNull($campaign->schedule_cancelled_at);
            } else {
                // The worker claimed the message first: the cancellation was refused and changed nothing.
                $this->assertSame('sending_started', $cancelled['code']);
                $this->assertSame([1, 1], [$worked['calls'], $this->callsFor($message)]);
                $this->assertSame(['sent', 'queued', 'queued', 'queued'], $statuses);
                $this->assertNull($campaign->schedule_cancelled_at);
            }
        }
    }

    private function scheduledCampaign(): Campaign
    {
        $review = app(CampaignReview::class);
        $campaign = $review->create('Örnek brief', SegmentRule::fromArray(ExampleBrief::rule()), Texts::same(Draft::normalized('Merhaba {{first_name}}', 'Konu', 'Gövde')));
        $version = $this->getJson("/api/campaigns/{$campaign->id}")->json('data.audience.version');
        $this->postJson("/api/campaigns/{$campaign->id}/approval", [
            'revision' => 1, 'audience_version' => $version, 'scheduled_for' => '2026-12-02T06:00:00Z',
        ])->assertOk();

        return $campaign->refresh();
    }

    /**
     * Send calls made for this message by any process: the app records every provider call.
     */
    private function callsFor(Message $message): int
    {
        return DB::table('provider_calls')->where('message_id', $message->id)->where('kind', 'send')->count();
    }
}

<?php

namespace Tests\Feature;

use App\Audience\SegmentRule;
use App\Campaigns\CampaignReview;
use App\Generation\Draft;
use App\Jobs\SendMessage;
use App\Models\Message;
use Database\Seeders\ReferenceAudienceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\ExampleBrief;
use Tests\Support\FakeProvider;
use Tests\Support\RunsQueue;
use Tests\Support\Texts;
use Tests\TestCase;

/**
 * The shared limit (R-10, DECISIONS.md §19) measured on the provider calls themselves, in real time, through the
 * real worker. Every call's answer is lost, so each message makes a call and a status lookup: both must take a slot.
 */
class DeliveryRateTest extends TestCase
{
    use RefreshDatabase;
    use RunsQueue;

    private const int MESSAGES = 160;

    public function test_calls_and_status_lookups_together_stay_under_100_per_second(): void
    {
        $this->seed(ReferenceAudienceSeeder::class);
        $provider = FakeProvider::install();
        $campaign = app(CampaignReview::class)->create('Hız sınırı', SegmentRule::fromArray(ExampleBrief::rule()), Texts::same(Draft::normalized('Merhaba', 'Konu', 'Gövde')));

        for ($i = 1; $i <= self::MESSAGES; $i++) {
            $phone = sprintf('+99980000%05d', $i);
            $recipient = DB::table('recipients')->insertGetId([
                'external_ref' => "rate-{$i}", 'first_name' => 'Hız', 'last_name' => (string) $i, 'phone' => $phone,
                'city' => 'İstanbul', 'sms_consent' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $message = DB::table('messages')->insertGetId([
                'campaign_id' => $campaign->id, 'recipient_id' => $recipient, 'recipient_name' => "Hız {$i}", 'channel' => 'sms',
                'address' => $phone, 'body' => 'Merhaba', 'idempotency_key' => (string) Str::uuid(), 'status' => 'queued', 'not_before' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $provider->sends($phone, 'lose');
            Queue::connection('database')->push(new SendMessage($message));
        }

        $this->work(2 * self::MESSAGES);

        $this->assertSame(self::MESSAGES, Message::query()->where('status', 'sent')->count());
        $this->assertEqualsCanonicalizing(
            array_merge(array_fill(0, self::MESSAGES, 'send'), array_fill(0, self::MESSAGES, 'lookup')),
            array_column($provider->calls, 'kind'),
        );
        $times = array_map(fn (array $call): int => (int) round($call['at'] * 1_000_000), $provider->calls);
        $this->assertLessThanOrEqual(100, ChannelRateLimiterTest::mostWithin($times, 1_000_000));
    }
}

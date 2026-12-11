<?php

namespace Tests\Feature;

use App\Delivery\ChannelRateLimiter;
use App\Enums\Channel;
use App\Providers\AppServiceProvider;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * The shared per-channel rate limit (R-10, DECISIONS.md §19) in a controlled clock: sleeping moves the test clock.
 */
class ChannelRateLimiterTest extends TestCase
{
    use RefreshDatabase;

    private ChannelRateLimiter $limiter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:30:00.000000', 'UTC'));
        $this->limiter = app(ChannelRateLimiter::class);
    }

    public function test_calls_are_spaced_so_no_second_holds_more_than_the_limit(): void
    {
        Sleep::fake(syncWithCarbon: true);

        $times = [];
        for ($i = 0; $i < 300; $i++) {
            $this->assertNull($this->limiter->acquire(Channel::Sms));
            $times[] = (int) now()->getPreciseTimestamp(6);
        }

        $gaps = array_map(fn (int $a, int $b): int => $b - $a, array_slice($times, 0, -1), array_slice($times, 1));
        $this->assertSame(10_500, $this->limiter->intervalUs());
        $this->assertSame([], array_filter($gaps, fn (int $gap): bool => $gap < 10_500), 'no two calls closer than 10.5 ms');
        $this->assertSame(96, self::mostWithin($times, 1_000_000), 'any one second');
        $this->assertSame(100, self::mostWithin($times, 1_050_000), 'any 1.05 seconds: room for 50 ms of network jitter');
    }

    public function test_a_setting_cannot_raise_the_limit_above_100_the_app_refuses_to_boot_instead(): void
    {
        foreach ([1, 100] as $accepted) {
            config(['delivery.rate_limit_per_second' => $accepted]);
            (new AppServiceProvider($this->app))->boot();
            $this->assertSame($accepted, ChannelRateLimiter::perSecond());
        }

        foreach ([101, 1000, 0] as $refused) {
            config(['delivery.rate_limit_per_second' => $refused]);
            try {
                (new AppServiceProvider($this->app))->boot();
                $this->fail("A limit of {$refused} was accepted.");
            } catch (InvalidArgumentException $refusal) {
                $this->assertStringContainsString("from 1 to 100 calls per second and channel (R-10); got {$refused}.", $refusal->getMessage());
            }
        }
    }

    public function test_negative_margins_refuse_boot_and_never_allocate_a_slot(): void
    {
        foreach ([-1, -1000, -1001] as $margin) {
            config(['delivery.rate_limit_margin_ms' => $margin]);

            foreach ([
                'boot' => fn () => (new AppServiceProvider($this->app))->boot(),
                'acquire' => fn () => $this->limiter->acquire(Channel::Sms),
            ] as $operation => $run) {
                try {
                    $run();
                    $this->fail("{$operation} accepted a negative margin of {$margin} ms.");
                } catch (InvalidArgumentException $refusal) {
                    $this->assertStringContainsString('DELIVERY_RATE_LIMIT_MARGIN_MS must be a non-negative integer', $refusal->getMessage());
                }
            }

            $this->assertDatabaseCount('channel_rate_limits', 0);
        }
    }

    public function test_valid_margins_keep_their_spacing(): void
    {
        foreach ([0 => 10_000, 50 => 10_500, 250 => 12_500] as $margin => $interval) {
            config(['delivery.rate_limit_margin_ms' => $margin]);
            (new AppServiceProvider($this->app))->boot();

            $this->assertSame($interval, $this->limiter->intervalUs());
        }
    }

    public function test_each_channel_has_its_own_limit(): void
    {
        Sleep::fake();

        for ($i = 0; $i < 50; $i++) {
            $this->assertNull($this->limiter->acquire(Channel::Sms));
        }

        // Fifty SMS slots are taken (≈0.5 s ahead); the email channel is still free right now.
        $this->assertNull($this->limiter->acquire(Channel::Email));
        Sleep::assertSleptTimes(49);
    }

    public function test_a_slot_too_far_away_is_not_taken_and_the_job_waits_in_the_queue_instead(): void
    {
        Sleep::fake();

        // The clock does not move: the slots pile up ahead of it, 1 s of them at most.
        for ($i = 0; $i < 96; $i++) {
            $this->assertNull($this->limiter->acquire(Channel::Sms));
        }
        $next = DB::table('channel_rate_limits')->where('channel', 'sms')->value('next_slot_us');

        // The next slot is 1.008 s ahead; the queue delays in whole seconds, so the job comes back in 2 s.
        $this->assertSame(2, $this->limiter->acquire(Channel::Sms));
        $this->assertSame($next, DB::table('channel_rate_limits')->where('channel', 'sms')->value('next_slot_us'), 'nothing taken');
    }

    public function test_a_429_holds_the_whole_channel_for_the_requested_time(): void
    {
        Sleep::fake(syncWithCarbon: true);

        $this->limiter->pause(Channel::Sms, 5);

        $this->assertSame(5, $this->limiter->acquire(Channel::Sms));
        $this->assertNull($this->limiter->acquire(Channel::Email));
        $this->travel(5)->seconds();
        $this->assertNull($this->limiter->acquire(Channel::Sms));

        // A shorter pause never shortens a longer one.
        $this->limiter->pause(Channel::Sms, 10);
        $this->limiter->pause(Channel::Sms, 2);
        $this->assertSame(10, $this->limiter->acquire(Channel::Sms));
    }

    /**
     * @param  list<int>  $times  sorted
     */
    public static function mostWithin(array $times, int $windowUs): int
    {
        $most = 0;
        for ($start = 0, $end = 0, $n = count($times); $end < $n; $end++) {
            while ($windowUs <= $times[$end] - $times[$start]) {
                $start++;
            }
            $most = max($most, $end - $start + 1);
        }

        return $most;
    }
}

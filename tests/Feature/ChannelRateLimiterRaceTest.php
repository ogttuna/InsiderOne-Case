<?php

namespace Tests\Feature;

use App\Delivery\ChannelRateLimiter;
use App\Enums\Channel;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\Support\Race;
use Tests\TestCase;

/**
 * Several worker processes share one limit (DECISIONS.md §19): three processes, each with its own database session,
 * start taking SMS slots at the same moment, in real time.
 */
class ChannelRateLimiterRaceTest extends TestCase
{
    use DatabaseTruncation;

    private const int PER_PROCESS = 70;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('channel_rate_limits')->insertOrIgnore([['channel' => 'sms', 'next_slot_us' => 0], ['channel' => 'email', 'next_slot_us' => 0]]);
    }

    protected function tearDown(): void
    {
        DB::table('channel_rate_limits')->delete();

        parent::tearDown();
    }

    public function test_workers_in_separate_processes_together_stay_under_the_limit(): void
    {
        $take = function (): array {
            $limiter = app(ChannelRateLimiter::class);
            $times = [];
            for ($i = 0; $i < self::PER_PROCESS; $i++) {
                while ($limiter->acquire(Channel::Sms) !== null) {
                    usleep(100_000);
                }
                $times[] = (int) (microtime(true) * 1_000_000);
            }

            return $times;
        };

        $race = Race::run("select channel from channel_rate_limits where channel = 'sms' for update", [], [$take, $take, $take]);

        $this->assertTrue($race['raced'], 'all three were waiting for the limit at the same time');
        $times = array_merge(...$race['results']);
        sort($times);
        $this->assertCount(3 * self::PER_PROCESS, $times);
        // Calls happen when each process wakes up for its slot, a little after it; the margin covers that.
        $this->assertLessThanOrEqual(100, ChannelRateLimiterTest::mostWithin($times, 1_000_000));
        // The slots are 10.5 ms apart; the first call may wake up a little later after its slot than the last one.
        $this->assertGreaterThanOrEqual(10_500 * (3 * self::PER_PROCESS - 1) - 5_000, end($times) - $times[0]);
    }
}

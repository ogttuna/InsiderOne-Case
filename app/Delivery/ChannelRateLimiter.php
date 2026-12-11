<?php

namespace App\Delivery;

use App\Enums\Channel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use InvalidArgumentException;

/**
 * At most `rate_limit_per_second` provider calls per second on a channel, for every campaign, worker and retry
 * together (R-10, DECISIONS.md §19).
 *
 * Each channel has one row with its next free call slot. Taking a slot locks the row, so workers get slots one
 * after the other, spaced (1000 ms + margin) / limit apart: 10.5 ms for 100 per second with a 50 ms margin. Any
 * second then holds at most 96 slots, and any 1.05 seconds at most 100. A call reaches the provider a moment after
 * its slot; as long as that moment is under the margin, the provider sees at most 100 calls in any second.
 *
 * A worker sleeps until its slot if it is near. A slot further away than `max_slot_wait_ms` is not taken: the job
 * goes back to the queue for that long instead of holding a worker. A 429 that arrives while a worker sleeps voids
 * its slot: it does not call before the provider's Retry-After has passed.
 */
final readonly class ChannelRateLimiter
{
    /** The brief's ceiling (R-10): no setting may raise the limit above it. */
    public const int MAX_PER_SECOND = 100;

    /**
     * The configured calls per second and channel, 1 to 100. Any other value is refused, never clamped: the app and
     * the workers check it at boot, so a setting above the ceiling stops them instead of sending faster.
     *
     * @throws InvalidArgumentException
     */
    public static function perSecond(): int
    {
        $limit = config('delivery.rate_limit_per_second');
        if (! is_int($limit) || $limit < 1 || $limit > self::MAX_PER_SECOND) {
            throw new InvalidArgumentException(sprintf(
                'DELIVERY_RATE_LIMIT must be from 1 to %d calls per second and channel (R-10); got %s.',
                self::MAX_PER_SECOND,
                var_export($limit, true),
            ));
        }

        return $limit;
    }

    /** A negative safety margin would shorten slots and bypass the per-second ceiling. */
    public static function marginMs(): int
    {
        $margin = config('delivery.rate_limit_margin_ms');
        if (! is_int($margin) || $margin < 0) {
            throw new InvalidArgumentException(sprintf(
                'DELIVERY_RATE_LIMIT_MARGIN_MS must be a non-negative integer; got %s.',
                var_export($margin, true),
            ));
        }

        return $margin;
    }

    /**
     * Takes the channel's next slot and waits until it comes.
     *
     * @return int|null null when the slot was taken and the call may be made now; otherwise the seconds to wait
     *                  before trying again, and no call may be made
     */
    public function acquire(Channel $channel): ?int
    {
        $interval = $this->intervalUs();
        $maxWait = (int) config('delivery.max_slot_wait_ms') * 1000;

        [$slot, $now, $taken] = DB::transaction(function () use ($channel, $interval, $maxWait): array {
            $next = $this->lockedNextSlot($channel);
            // Read the clock only once the row is ours: a worker that waited for the lock must not take a slot in
            // the past, or its call would land right next to the previous one.
            $now = self::nowUs();
            $slot = max($next, $now);

            if ($slot - $now > $maxWait) {
                return [$slot, $now, false];
            }

            DB::table('channel_rate_limits')->where('channel', $channel->value)->update(['next_slot_us' => $slot + $interval]);

            return [$slot, $now, true];
        });

        if (! $taken) {
            return max(1, (int) ceil(($slot - $now) / 1_000_000));
        }

        if ($slot > $now) {
            Sleep::usleep($slot - $now);

            // Another worker's call may have got a 429 meanwhile: then this slot is void.
            $pausedUntil = (int) DB::table('channel_rate_limits')->where('channel', $channel->value)->value('paused_until_us');
            $now = self::nowUs();

            if ($pausedUntil > $now) {
                return max(1, (int) ceil(($pausedUntil - $now) / 1_000_000));
            }
        }

        return null;
    }

    /**
     * After a 429: no call on the channel, from any worker, before the provider's Retry-After has passed. Slots
     * already taken are voided too (acquire()).
     */
    public function pause(Channel $channel, int $seconds): void
    {
        DB::transaction(function () use ($channel, $seconds): void {
            $until = self::nowUs() + $seconds * 1_000_000;
            $this->lockedNextSlot($channel);

            DB::update(
                'update channel_rate_limits set next_slot_us = greatest(next_slot_us, ?), paused_until_us = greatest(paused_until_us, ?) where channel = ?',
                [$until, $until, $channel->value],
            );
        });
    }

    public function intervalUs(): int
    {
        return (int) ceil((1_000_000 + self::marginMs() * 1000) / self::perSecond());
    }

    private function lockedNextSlot(Channel $channel): int
    {
        $select = fn (): mixed => DB::table('channel_rate_limits')->where('channel', $channel->value)->lockForUpdate()->value('next_slot_us');
        $next = $select();

        if ($next === null) {
            DB::table('channel_rate_limits')->insertOrIgnore(['channel' => $channel->value, 'next_slot_us' => 0]);
            $next = $select();
        }

        return (int) $next;
    }

    private static function nowUs(): int
    {
        return (int) now()->getPreciseTimestamp(6);
    }
}

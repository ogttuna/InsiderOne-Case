import { describe, expect, it } from 'vitest';
import { deliveryProgress, isSettled } from './delivery';
import { responseOrder } from './responseOrder';
import type { Delivery, DeliveryState } from '@/types/delivery';

const report = (state: DeliveryState, pending: number): Delivery => ({ state, total: 4, pending }) as Delivery;

describe('following a delivery', () => {
    it('keeps following while it waits for its time or sends, and stops in every other state', () => {
        expect(['scheduled', 'sending'].map((state) => isSettled(state as DeliveryState))).toEqual([false, false]);
        expect(['draft', 'not_sent', 'cancelled', 'done'].map((state) => isSettled(state as DeliveryState))).toEqual([
            true,
            true,
            true,
            true,
        ]);
    });

    it('never goes back from sending to waiting, nor from cancelled to waiting, on a late answer', () => {
        const order = responseOrder<Delivery>(deliveryProgress);
        const early = order.issue();
        const late = order.issue();
        expect(order.accept(late, report('sending', 4))).toBe(true);
        // Issued earlier, computed before the time came: same counts, but behind.
        expect(order.accept(early, report('scheduled', 4))).toBe(false);

        const cancelled = responseOrder<Delivery>(deliveryProgress);
        const before = cancelled.issue();
        expect(cancelled.accept(cancelled.issue(), report('cancelled', 0))).toBe(true);
        expect(cancelled.accept(before, report('scheduled', 4))).toBe(false);
    });
});

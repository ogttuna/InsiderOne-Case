import { describe, expect, it } from 'vitest';
import { responseOrder } from './responseOrder';

interface Shown {
    revision: number;
    label: string;
}

const byRevision = () => responseOrder<Shown>((value) => [value.revision]);

describe('responseOrder', () => {
    it('shows answers in the order their requests were issued when they are equally far along', () => {
        const order = byRevision();
        const first = order.issue();
        const second = order.issue();

        expect(order.accept(second, { revision: 1, label: 'second' })).toBe(true);
        expect(order.accept(first, { revision: 1, label: 'first, late' })).toBe(false);
    });

    it('never lets a late answer take the screen back to an earlier state', () => {
        const order = byRevision();
        const reload = order.issue();
        const save = order.issue();

        // The save answers first with revision 2; the reload, computed before the save, arrives afterwards.
        expect(order.accept(save, { revision: 2, label: 'saved' })).toBe(true);
        expect(order.accept(reload, { revision: 1, label: 'stale reload' })).toBe(false);
    });

    it('shows a further state even if its request was issued earlier', () => {
        const order = byRevision();
        const approve = order.issue();
        const reload = order.issue();

        // The reload was computed before the approval committed and arrives first; the approval then still counts.
        expect(order.accept(reload, { revision: 1, label: 'draft' })).toBe(true);
        expect(order.accept(approve, { revision: 2, label: 'approved' })).toBe(true);
    });

    it('compares progress element by element', () => {
        const order = responseOrder<number[]>((value) => value);
        expect(order.accept(order.issue(), [0, 3])).toBe(true);
        expect(order.accept(order.issue(), [1, 1])).toBe(true);
        expect(order.accept(order.issue(), [0, 9])).toBe(false);
        expect(order.accept(order.issue(), [1, 1, 0])).toBe(true);
    });
});

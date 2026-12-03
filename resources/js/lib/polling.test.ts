import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextPollDelay, withTimeLimit } from './polling';

describe('nextPollDelay', () => {
    it('keeps the normal interval while answers come', () => {
        expect(nextPollDelay(1500, 0)).toBe(1500);
    });

    it('waits longer after each failure in a row, up to the maximum', () => {
        expect([1, 2, 3, 4, 10].map((failures) => nextPollDelay(1500, failures))).toEqual([
            3000, 6000, 12_000, 15_000, 15_000,
        ]);
        expect(nextPollDelay(5000, 2, 30_000)).toBe(20_000);
    });
});

describe('withTimeLimit', () => {
    afterEach(() => {
        vi.useRealTimers();
    });

    /** A request that never answers; it ends only when its signal is aborted. */
    function hanging(signal: AbortSignal): Promise<string> {
        return new Promise((_, reject) => signal.addEventListener('abort', () => reject(new Error('aborted'))));
    }

    it('gives the answer when it comes in time', async () => {
        await expect(withTimeLimit(() => Promise.resolve('answer'), 1000)).resolves.toEqual({
            done: true,
            value: 'answer',
        });
    });

    it('stops a request that does not answer in time and says it timed out', async () => {
        vi.useFakeTimers();
        let signal: AbortSignal | undefined;
        const result = withTimeLimit((s) => {
            signal = s;
            return hanging(s);
        }, 1000);

        await vi.advanceTimersByTimeAsync(999);
        expect(signal?.aborted).toBe(false);
        await vi.advanceTimersByTimeAsync(1);

        await expect(result).resolves.toEqual({ done: false, reason: 'timeout' });
        expect(signal?.aborted).toBe(true);
    });

    it('tells a cancelled request apart from one that timed out', async () => {
        const cancel = new AbortController();
        const result = withTimeLimit(hanging, 1000, cancel.signal);
        cancel.abort();

        await expect(result).resolves.toEqual({ done: false, reason: 'cancelled' });
    });

    it('does not take an answer that arrives after the limit, even if the request ignored the abort', async () => {
        vi.useFakeTimers();
        let answer!: (value: string) => void;
        const result = withTimeLimit(() => new Promise<string>((resolve) => (answer = resolve)), 1000);

        await vi.advanceTimersByTimeAsync(1000);
        answer('late');

        await expect(result).resolves.toEqual({ done: false, reason: 'timeout' });
    });
});

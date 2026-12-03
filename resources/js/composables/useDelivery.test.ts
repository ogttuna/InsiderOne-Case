import { afterEach, describe, expect, it, vi } from 'vitest';
import { POLL_MS, POLL_TIMEOUT_MS, useDelivery } from '@/composables/useDelivery';

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

const SENDING = {
    state: 'sending',
    total: 4,
    pending: 4,
    channels: {},
    messages: [],
};

describe('useDelivery', () => {
    it('says when the server does not answer in time, keeps the last state and asks again', async () => {
        vi.useFakeTimers();
        const answers: Array<'hang' | object> = [{ data: SENDING }, 'hang', { data: SENDING }];
        vi.stubGlobal(
            'fetch',
            vi.fn((_url: string, init?: RequestInit) => {
                const answer = answers.shift() ?? 'hang';
                if (answer === 'hang') {
                    return new Promise<Response>((_, reject) =>
                        init?.signal?.addEventListener('abort', () =>
                            reject(new DOMException('aborted', 'AbortError')),
                        ),
                    );
                }
                return Promise.resolve(new Response(JSON.stringify(answer), { status: 200 }));
            }),
        );
        const dashboard = useDelivery(7);

        void dashboard.refresh();
        await vi.advanceTimersByTimeAsync(0);
        expect([dashboard.delivery.value?.state, dashboard.pollError.value]).toEqual(['sending', null]);

        await vi.advanceTimersByTimeAsync(POLL_MS + POLL_TIMEOUT_MS);
        expect(dashboard.pollError.value).toBe(`Sunucu ${POLL_TIMEOUT_MS / 1000} sn içinde yanıt vermedi.`);
        expect(dashboard.delivery.value?.state).toBe('sending');
        expect(dashboard.polling.value).toBe(true);

        await vi.advanceTimersByTimeAsync(POLL_MS * 2);
        expect([dashboard.pollError.value, dashboard.failures.value]).toEqual([null, 0]);
        dashboard.dispose();
    });
});

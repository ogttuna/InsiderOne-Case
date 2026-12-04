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

    it('cancels a scheduled delivery, says why when it is refused, and shows the state the server reports', async () => {
        const scheduled = { ...SENDING, state: 'scheduled' };
        const answers: Array<[number, object]> = [
            [200, { data: scheduled }],
            [
                409,
                { message: 'Planlanan saat geldi ve gönderim başladı; artık iptal edilemez.', code: 'sending_started' },
            ],
            [200, { data: SENDING }],
        ];
        const requests: string[] = [];
        vi.stubGlobal(
            'fetch',
            vi.fn((url: string, init?: RequestInit) => {
                requests.push(`${init?.method ?? 'GET'} ${url}`);
                const [status, body] = answers.shift() ?? [200, { data: SENDING }];
                return Promise.resolve(new Response(JSON.stringify(body), { status }));
            }),
        );
        const dashboard = useDelivery(7);

        await dashboard.refresh();
        expect([dashboard.delivery.value?.state, dashboard.polling.value]).toEqual(['scheduled', true]);

        await dashboard.cancelSchedule();
        expect(dashboard.cancelNotice.value).toEqual({
            kind: 'error',
            message: 'İptal edilmedi: Planlanan saat geldi ve gönderim başladı; artık iptal edilemez.',
        });
        expect(dashboard.delivery.value?.state).toBe('sending');
        expect(requests).toEqual([
            'GET /api/campaigns/7/delivery',
            'POST /api/campaigns/7/schedule-cancellation',
            'GET /api/campaigns/7/delivery',
        ]);
        dashboard.dispose();
    });

    it('after a cancellation whose answer was lost, asks for the state instead of guessing', async () => {
        const cancelled = { ...SENDING, state: 'cancelled', pending: 0 };
        let call = 0;
        vi.stubGlobal(
            'fetch',
            vi.fn(() => {
                call++;
                return call === 2
                    ? Promise.reject(new TypeError('network down'))
                    : Promise.resolve(
                          new Response(
                              JSON.stringify({ data: call === 1 ? { ...SENDING, state: 'scheduled' } : cancelled }),
                              { status: 200 },
                          ),
                      );
            }),
        );
        const dashboard = useDelivery(7);

        await dashboard.refresh();
        await dashboard.cancelSchedule();

        expect(dashboard.cancelNotice.value?.kind).toBe('info');
        expect([dashboard.delivery.value?.state, dashboard.polling.value]).toEqual(['cancelled', false]);
        dashboard.dispose();
    });
});

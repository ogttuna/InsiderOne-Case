import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { HEALTH_TIMEOUT_MS, METRICS_TIMEOUT_MS, SYSTEM_POLL_MS, useSystemStatus } from '@/composables/useSystemStatus';
import type { Health } from '@/types/monitoring';

const check = { status: 'ok' as const };
const OK: Health = {
    status: 'ok',
    checked_at: '2026-12-03T12:00:00Z',
    checks: { database: check, queue: check, delivery: check },
};
const UNHEALTHY: Health = {
    status: 'unhealthy',
    checked_at: '2026-12-03T12:00:05Z',
    checks: {
        database: { status: 'fail', message: 'Veritabanı 3 sn içinde yanıt vermedi.' },
        queue: { status: 'unknown' },
        delivery: { status: 'unknown' },
    },
};

type Answer = { status: number; body: unknown } | 'hang';

/** fetch answered per address, in order; `hang` never answers and ends only when its request is aborted. */
function serve(answers: Record<string, Answer[]>) {
    return vi.fn((url: string, init?: RequestInit) => {
        const answer = answers[url]?.shift() ?? 'hang';
        if (answer === 'hang') {
            return new Promise<Response>((_, reject) =>
                init?.signal?.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError'))),
            );
        }
        return Promise.resolve(new Response(JSON.stringify(answer.body), { status: answer.status }));
    });
}

beforeEach(() => {
    vi.useFakeTimers();
});

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

describe('useSystemStatus', () => {
    it('shows the readiness answer while the metrics are still on their way', async () => {
        vi.stubGlobal('fetch', serve({ '/api/metrics': ['hang'], '/api/health': [{ status: 503, body: UNHEALTHY }] }));
        const status = useSystemStatus();

        void status.refresh();
        await vi.advanceTimersByTimeAsync(0);

        expect(status.health.value?.status).toBe('unhealthy');
        expect(status.healthError.value).toBeNull();
        expect(status.metrics.value).toBeNull();
        status.dispose();
    });

    it('says when the readiness check gets no answer in time, instead of showing the last ok as current', async () => {
        vi.stubGlobal(
            'fetch',
            serve({
                '/api/metrics': [{ status: 200, body: { data: {} } }],
                '/api/health': [{ status: 200, body: OK }, 'hang', { status: 200, body: OK }],
            }),
        );
        const status = useSystemStatus();
        void status.refresh();
        await vi.advanceTimersByTimeAsync(0);
        expect([status.health.value?.status, status.healthError.value]).toEqual(['ok', null]);

        // The next check does not answer: once its limit has passed, the screen is told.
        await vi.advanceTimersByTimeAsync(SYSTEM_POLL_MS + HEALTH_TIMEOUT_MS - 1);
        expect(status.healthError.value).toBeNull();
        await vi.advanceTimersByTimeAsync(1);
        expect(status.healthError.value).toBe(`Sağlık kontrolü ${HEALTH_TIMEOUT_MS / 1000} sn içinde yanıt vermedi.`);
        expect(status.healthFailures.value).toBe(1);

        // It asks again, later than usual, and the next answer is current again.
        await vi.advanceTimersByTimeAsync(SYSTEM_POLL_MS * 2);
        expect([status.health.value?.status, status.healthError.value, status.healthFailures.value]).toEqual([
            'ok',
            null,
            0,
        ]);
        status.dispose();
    });

    it('says when the metrics get no answer in time, while the readiness check goes on', async () => {
        vi.stubGlobal(
            'fetch',
            serve({
                '/api/metrics': ['hang'],
                '/api/health': [
                    { status: 200, body: OK },
                    { status: 503, body: UNHEALTHY },
                ],
            }),
        );
        const status = useSystemStatus();
        void status.refresh();
        await vi.advanceTimersByTimeAsync(SYSTEM_POLL_MS);

        // The readiness check was asked again on time, though the metrics have not answered yet.
        expect(status.health.value?.status).toBe('unhealthy');
        expect(status.metricsError.value).toBeNull();

        await vi.advanceTimersByTimeAsync(METRICS_TIMEOUT_MS - SYSTEM_POLL_MS);
        expect(status.metricsError.value).toBe(`Metrikler ${METRICS_TIMEOUT_MS / 1000} sn içinde gelmedi.`);
        status.dispose();
    });

    it('a readiness answer that cannot be read is a failure, not a state', async () => {
        vi.stubGlobal(
            'fetch',
            serve({ '/api/metrics': ['hang'], '/api/health': [{ status: 502, body: 'Bad gateway' }] }),
        );
        const status = useSystemStatus();
        void status.refresh();
        await vi.advanceTimersByTimeAsync(0);

        expect(status.health.value).toBeNull();
        expect(status.healthError.value).toBe('Sağlık kontrolünün cevabı okunamadı (HTTP 502).');
        status.dispose();
    });
});

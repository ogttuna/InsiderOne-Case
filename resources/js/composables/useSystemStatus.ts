import { ref, type Ref } from 'vue';
import { api } from '@/lib/api';
import { nextPollDelay, withTimeLimit } from '@/lib/polling';
import type { Health, Metrics } from '@/types/monitoring';

export const SYSTEM_POLL_MS = 5000;
const MAX_DELAY_MS = 30_000;

/** The server answers the readiness check within about 3 s however the database fails (DECISIONS.md §21). */
export const HEALTH_TIMEOUT_MS = 8000;
export const METRICS_TIMEOUT_MS = 10_000;

type Read<T> = { ok: true; value: T } | { ok: false; message: string };

/**
 * One address asked every 5 s on its own: a slow answer from the other never holds this one back. The last known
 * value stays, but a request that fails or gets no answer within its limit is reported at once (`error`), so the
 * screen never shows the last value as current; the next request waits longer after each failure in a row (TK-7).
 */
function follow<T>(read: (signal: AbortSignal) => Promise<Read<T>>, limitMs: number, timeoutMessage: string) {
    const value = ref(null) as Ref<T | null>;
    const error = ref<string | null>(null);
    const failures = ref(0);
    const updatedAt = ref<Date | null>(null);
    let timer: ReturnType<typeof setTimeout> | undefined;
    let current: AbortController | undefined;
    let disposed = false;

    async function refresh(): Promise<void> {
        clearTimeout(timer);
        // A manual refresh replaces a request still waiting.
        current?.abort();
        const own = new AbortController();
        current = own;

        const result = await withTimeLimit(read, limitMs, own.signal);
        if (disposed || current !== own || (!result.done && result.reason === 'cancelled')) {
            return;
        }

        const answer: Read<T> = result.done ? result.value : { ok: false, message: timeoutMessage };
        if (answer.ok) {
            value.value = answer.value;
            updatedAt.value = new Date();
            error.value = null;
            failures.value = 0;
        } else {
            error.value = answer.message;
            failures.value++;
        }
        timer = setTimeout(() => void refresh(), nextPollDelay(SYSTEM_POLL_MS, failures.value, MAX_DELAY_MS));
    }

    function dispose(): void {
        disposed = true;
        clearTimeout(timer);
        current?.abort();
    }

    return { value, error, failures, updatedAt, refresh, dispose };
}

/**
 * Follows the metrics and the readiness check (DECISIONS.md §21) while the screen is open, each on its own.
 */
export function useSystemStatus() {
    const metrics = follow<Metrics>(
        async (signal) => {
            const result = await api<Metrics>('GET', '/api/metrics', undefined, signal);
            return result.ok ? { ok: true, value: result.data } : { ok: false, message: result.error.message };
        },
        METRICS_TIMEOUT_MS,
        `Metrikler ${METRICS_TIMEOUT_MS / 1000} sn içinde gelmedi.`,
    );
    const health = follow<Health>(
        readHealth,
        HEALTH_TIMEOUT_MS,
        `Sağlık kontrolü ${HEALTH_TIMEOUT_MS / 1000} sn içinde yanıt vermedi.`,
    );

    return {
        metrics: metrics.value,
        metricsError: metrics.error,
        metricsFailures: metrics.failures,
        metricsUpdatedAt: metrics.updatedAt,
        health: health.value,
        healthError: health.error,
        healthFailures: health.failures,
        healthUpdatedAt: health.updatedAt,
        refresh: () => Promise.all([metrics.refresh(), health.refresh()]).then(() => undefined),
        dispose: () => {
            metrics.dispose();
            health.dispose();
        },
    };
}

/** The readiness answer is a state even when it says the app is unhealthy (503); anything else is a failure. */
async function readHealth(signal: AbortSignal): Promise<Read<Health>> {
    let response: Response;
    try {
        response = await fetch('/api/health', { headers: { Accept: 'application/json' }, signal });
    } catch (error) {
        if (signal.aborted) {
            throw error;
        }
        return { ok: false, message: 'Sağlık kontrolüne ulaşılamadı.' };
    }

    try {
        const body = (await response.json()) as Partial<Health>;
        if (typeof body.status === 'string' && typeof body.checks === 'object' && body.checks !== null) {
            return { ok: true, value: body as Health };
        }
    } catch (error) {
        if (signal.aborted) {
            throw error;
        }
    }
    return { ok: false, message: `Sağlık kontrolünün cevabı okunamadı (HTTP ${response.status}).` };
}

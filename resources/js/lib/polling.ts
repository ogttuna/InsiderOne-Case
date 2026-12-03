/**
 * How long to wait before asking again (TK-7): the normal interval while answers come, and twice as long after each
 * failure in a row, up to `max`. One failure never stops the polling; a recovered connection returns to the normal
 * interval.
 */
export function nextPollDelay(baseMs: number, failures: number, maxMs = 15_000): number {
    if (failures <= 0) {
        return baseMs;
    }
    return Math.min(maxMs, baseMs * 2 ** failures);
}

export type TimeLimited<T> = { done: true; value: T } | { done: false; reason: 'timeout' | 'cancelled' };

/**
 * Runs one request with a time limit: a request still waiting after `limitMs` is aborted and reported as `timeout`,
 * so a screen never keeps showing its last state as current while an answer may never come. `cancel` aborts it from
 * outside (a newer request replaced it); an answer that arrives after either is not taken.
 */
export async function withTimeLimit<T>(
    request: (signal: AbortSignal) => Promise<T>,
    limitMs: number,
    cancel?: AbortSignal,
): Promise<TimeLimited<T>> {
    const controller = new AbortController();
    let timedOut = false;
    const timer = setTimeout(() => {
        timedOut = true;
        controller.abort();
    }, limitMs);
    const onCancel = () => controller.abort();
    cancel?.addEventListener('abort', onCancel);
    const stopped = (): TimeLimited<T> => ({ done: false, reason: timedOut ? 'timeout' : 'cancelled' });

    try {
        const value = await request(controller.signal);
        return controller.signal.aborted ? stopped() : { done: true, value };
    } catch (error) {
        if (controller.signal.aborted) {
            return stopped();
        }
        throw error;
    } finally {
        clearTimeout(timer);
        cancel?.removeEventListener('abort', onCancel);
    }
}

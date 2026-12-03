import { getCurrentScope, onScopeDispose, ref } from 'vue';

export type StreamStatus = 'idle' | 'streaming' | 'completed' | 'failed' | 'cancelled';

type StreamEvent = { type: string; message?: string };

/**
 * POSTs to an NDJSON endpoint and hands every event to `onEvent` as it arrives.
 *
 * The stream counts as complete only when a `done` event arrives. An `error` event, a body that ends without
 * `done`, or a broken connection all end as `failed`; the HTTP layer alone cannot tell a finished answer from a
 * cut-off one.
 *
 * Only the latest run is listened to: starting a new run aborts the previous request, and anything the previous run
 * still produces (late events, its abort error) is ignored, so it can never overwrite the new run's state.
 *
 * Leaving the screen does the same: when the component that started the run goes away (another page was opened),
 * its request is aborted and nothing it still delivers is handled. The server notices the closed connection and
 * stops, so a generation left halfway is never finished and saved (DECISIONS.md §15).
 */
export function useNdjsonStream<E extends StreamEvent>() {
    const status = ref<StreamStatus>('idle');
    const error = ref<string | null>(null);
    let controller: AbortController | null = null;
    let latestRun = 0;

    if (getCurrentScope() !== undefined) {
        onScopeDispose(() => {
            latestRun++;
            controller?.abort();
        });
    }

    async function start(url: string, body: unknown, onEvent: (event: E) => void): Promise<void> {
        controller?.abort();
        const current = new AbortController();
        controller = current;
        const run = ++latestRun;
        const isLatest = (): boolean => run === latestRun;
        const finish = (next: StreamStatus, message: string | null = null): void => {
            if (isLatest()) {
                status.value = next;
                error.value = message;
            }
        };

        status.value = 'streaming';
        error.value = null;

        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/x-ndjson' },
                body: JSON.stringify(body),
                signal: current.signal,
            });

            if (!response.ok || response.body === null) {
                finish('failed', await failureMessage(response));
                return;
            }

            const reader = response.body.pipeThrough(new TextDecoderStream()).getReader();
            let buffer = '';

            for (;;) {
                const { value, done } = await reader.read();
                if (!isLatest()) {
                    await reader.cancel();
                    return;
                }
                if (done) {
                    break;
                }

                buffer += value;
                let newline = buffer.indexOf('\n');

                while (newline >= 0) {
                    const line = buffer.slice(0, newline).trim();
                    buffer = buffer.slice(newline + 1);
                    newline = buffer.indexOf('\n');

                    if (line === '' || !isLatest()) {
                        continue;
                    }

                    const event = JSON.parse(line) as E;
                    onEvent(event);

                    if (event.type === 'done') {
                        finish('completed');
                        return;
                    }
                    if (event.type === 'error') {
                        finish('failed', event.message ?? 'Bilinmeyen bir hata oluştu.');
                        return;
                    }
                }
            }

            finish('failed', 'Bağlantı yanıt tamamlanmadan kapandı.');
        } catch {
            if (current.signal.aborted) {
                finish('cancelled');
            } else {
                finish('failed', 'Bağlantı koptu; yanıt tamamlanmadı.');
            }
        }
    }

    function cancel(): void {
        controller?.abort();
    }

    return { status, error, start, cancel };
}

async function failureMessage(response: Response): Promise<string> {
    try {
        const body = (await response.json()) as { message?: unknown };
        if (typeof body.message === 'string' && body.message !== '') {
            return body.message;
        }
    } catch {
        // Not JSON: fall through to the status code.
    }
    return `Sunucu hatası (HTTP ${response.status}).`;
}

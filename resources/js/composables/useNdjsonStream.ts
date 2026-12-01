import { ref } from 'vue';

export type StreamStatus = 'idle' | 'streaming' | 'completed' | 'failed' | 'cancelled';

type StreamEvent =
    { type: 'delta'; text: string } | { type: 'done'; stop_reason: string | null } | { type: 'error'; message: string };

/**
 * POSTs to an NDJSON endpoint and exposes the text as it arrives.
 *
 * The answer counts as complete only when a `done` event arrives. If the body ends without one, or the connection
 * breaks, the status becomes `failed`; the HTTP layer alone cannot tell a finished answer from a cut-off one.
 */
export function useNdjsonStream() {
    const text = ref('');
    const status = ref<StreamStatus>('idle');
    const error = ref<string | null>(null);
    const chunks = ref(0);
    const firstChunkMs = ref<number | null>(null);
    const totalMs = ref<number | null>(null);
    let controller: AbortController | null = null;

    async function start(url: string, body: unknown): Promise<void> {
        controller?.abort();
        const current = new AbortController();
        controller = current;

        text.value = '';
        error.value = null;
        chunks.value = 0;
        firstChunkMs.value = null;
        totalMs.value = null;
        status.value = 'streaming';

        const startedAt = performance.now();
        const finish = (next: StreamStatus, message: string | null = null): void => {
            status.value = next;
            error.value = message;
            totalMs.value = Math.round(performance.now() - startedAt);
        };

        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/x-ndjson' },
                body: JSON.stringify(body),
                signal: current.signal,
            });

            if (!response.ok || response.body === null) {
                finish('failed', `Sunucu hatası (HTTP ${response.status}).`);
                return;
            }

            const reader = response.body.pipeThrough(new TextDecoderStream()).getReader();
            let buffer = '';

            for (;;) {
                const { value, done } = await reader.read();
                if (done) {
                    break;
                }

                buffer += value;
                let newline = buffer.indexOf('\n');

                while (newline >= 0) {
                    const line = buffer.slice(0, newline).trim();
                    buffer = buffer.slice(newline + 1);
                    newline = buffer.indexOf('\n');

                    if (line === '') {
                        continue;
                    }

                    const event = JSON.parse(line) as StreamEvent;

                    if (event.type === 'delta') {
                        firstChunkMs.value ??= Math.round(performance.now() - startedAt);
                        text.value += event.text;
                        chunks.value++;
                    } else if (event.type === 'done') {
                        finish('completed');
                        return;
                    } else {
                        finish('failed', event.message);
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

    return { text, status, error, chunks, firstChunkMs, totalMs, start, cancel };
}

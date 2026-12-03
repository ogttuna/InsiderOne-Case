import { effectScope } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { useNdjsonStream } from '@/composables/useNdjsonStream';

type Event = { type: string; message?: string; text?: string };

/** A response whose NDJSON body the test writes line by line. */
function controllableResponse() {
    let controller!: ReadableStreamDefaultController<Uint8Array>;
    const body = new ReadableStream<Uint8Array>({
        start(c) {
            controller = c;
        },
    });
    const encoder = new TextEncoder();

    return {
        response: new Response(body, { status: 200, headers: { 'Content-Type': 'application/x-ndjson' } }),
        send: (event: Event) => controller.enqueue(encoder.encode(`${JSON.stringify(event)}\n`)),
        close: () => controller.close(),
    };
}

/** A fetch call the test answers (or fails) whenever it wants, ignoring the abort signal on purpose. */
function pendingFetch() {
    let resolve!: (response: Response) => void;
    let reject!: (error: unknown) => void;
    const promise = new Promise<Response>((res, rej) => {
        resolve = res;
        reject = rej;
    });
    return { promise, resolve, reject };
}

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('useNdjsonStream', () => {
    it('completes only when a done event arrives', async () => {
        const body = controllableResponse();
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(body.response));
        const stream = useNdjsonStream<Event>();
        const seen: string[] = [];

        const run = stream.start('/api/x', {}, (event) => seen.push(event.type));
        body.send({ type: 'delta', text: 'Merhaba' });
        body.send({ type: 'done' });
        await run;

        expect(seen).toEqual(['delta', 'done']);
        expect(stream.status.value).toBe('completed');
    });

    it('treats a body that ends without done as a failure', async () => {
        const body = controllableResponse();
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(body.response));
        const stream = useNdjsonStream<Event>();

        const run = stream.start('/api/x', {}, () => {});
        body.send({ type: 'delta', text: 'Merhaba' });
        body.close();
        await run;

        expect(stream.status.value).toBe('failed');
        expect(stream.error.value).toBe('Bağlantı yanıt tamamlanmadan kapandı.');
    });

    it('keeps a newer run safe from the previous run’s abort error and late events', async () => {
        const first = pendingFetch();
        const second = controllableResponse();
        vi.stubGlobal('fetch', vi.fn().mockReturnValueOnce(first.promise).mockResolvedValueOnce(second.response));
        const stream = useNdjsonStream<Event>();
        const seen: string[] = [];

        const firstRun = stream.start('/api/x', {}, (event) => seen.push(`first:${event.type}`));
        const secondRun = stream.start('/api/x', {}, (event) => seen.push(`second:${event.type}`));
        second.send({ type: 'delta', text: 'yeni' });
        await vi.waitFor(() => expect(seen).toEqual(['second:delta']));

        // The previous request fails only now, as an aborted fetch does; it must not mark the new run cancelled.
        first.reject(new DOMException('The operation was aborted.', 'AbortError'));
        await firstRun;
        expect(stream.status.value).toBe('streaming');

        second.send({ type: 'done' });
        await secondRun;
        expect(stream.status.value).toBe('completed');
        expect(seen).toEqual(['second:delta', 'second:done']);
    });

    it('ignores events the previous run still delivers after a newer run started', async () => {
        const first = pendingFetch();
        const late = controllableResponse();
        const second = controllableResponse();
        vi.stubGlobal('fetch', vi.fn().mockReturnValueOnce(first.promise).mockResolvedValueOnce(second.response));
        const stream = useNdjsonStream<Event>();
        const seen: string[] = [];

        const firstRun = stream.start('/api/x', {}, (event) => seen.push(`first:${event.type}`));
        const secondRun = stream.start('/api/x', {}, (event) => seen.push(`second:${event.type}`));

        // The previous request answers late, with an error event, while the new run is still streaming.
        first.resolve(late.response);
        late.send({ type: 'error', message: 'eski hata' });
        late.close();
        await firstRun;

        second.send({ type: 'done' });
        await secondRun;

        expect(seen).toEqual(['second:done']);
        expect(stream.status.value).toBe('completed');
        expect(stream.error.value).toBeNull();
    });

    it('aborts the request when its screen goes away and handles nothing it still delivers', async () => {
        const body = controllableResponse();
        const fetch = vi.fn().mockResolvedValue(body.response);
        vi.stubGlobal('fetch', fetch);
        const scope = effectScope();
        const stream = scope.run(() => useNdjsonStream<Event>());
        const seen: string[] = [];

        const run = stream?.start('/api/x', {}, (event) => seen.push(event.type));
        body.send({ type: 'delta', text: 'Merhaba' });
        await vi.waitFor(() => expect(seen).toEqual(['delta']));

        // Another page opens: the component's scope is stopped.
        scope.stop();
        const signal = (fetch.mock.calls[0]?.[1] as RequestInit).signal;
        expect(signal?.aborted).toBe(true);

        // Whatever the request still delivers is ignored, even a done.
        body.send({ type: 'done' });
        body.close();
        await run;

        expect(seen).toEqual(['delta']);
        expect(stream?.status.value).toBe('streaming');
    });
});

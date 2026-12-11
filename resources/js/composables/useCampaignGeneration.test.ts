import { afterEach, describe, expect, it, vi } from 'vitest';
import { useCampaignGeneration } from '@/composables/useCampaignGeneration';

function response() {
    let controller!: ReadableStreamDefaultController<Uint8Array>;
    const body = new ReadableStream<Uint8Array>({
        start(c) {
            controller = c;
        },
    });
    const encoder = new TextEncoder();
    return {
        response: new Response(body, { headers: { 'Content-Type': 'application/x-ndjson' } }),
        send: (event: Record<string, unknown>) => controller.enqueue(encoder.encode(`${JSON.stringify(event)}\n`)),
        close: () => controller.close(),
    };
}

afterEach(() => vi.unstubAllGlobals());

describe('generation corrections', () => {
    it('clears both variants and languages before the replacement streams, keeping the validated audience', async () => {
        const body = response();
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(body.response));
        const generation = useCampaignGeneration();
        const run = generation.generate('Brief', true);
        body.send({ type: 'audience', rule: {}, summary: ['İstanbul'], counts: {} });
        for (const variant of ['a', 'b']) {
            for (const language of ['tr', 'en']) {
                for (const field of ['sms.text', 'email.subject', 'email.body']) {
                    body.send({ type: 'delta', variant, language, field, text: 'eski' });
                }
            }
        }
        await vi.waitFor(() => expect(generation.textsB.en['email.body']).toBe('eski'));

        body.send({ type: 'repairing', stage: 'content', attempt: 1, limit: 2 });
        await vi.waitFor(() => expect(generation.repair.value?.attempt).toBe(1));
        for (const one of [generation.texts.tr, generation.texts.en, generation.textsB.tr, generation.textsB.en]) {
            expect(Object.values(one)).toEqual(['', '', '']);
        }
        expect(generation.audience.value?.summary).toEqual(['İstanbul']);
        expect(generation.result.value).toBeNull();
        expect(generation.phase.value).toBe('content');
        body.send({ type: 'delta', variant: 'b', language: 'en', field: 'sms.text', text: 'replacement' });
        await vi.waitFor(() => expect(generation.textsB.en['sms.text']).toBe('replacement'));

        body.send({ type: 'error', code: 'invalid_output', message: 'İki düzeltme de başarısız' });
        await run;
        expect(generation.phase.value).toBe('failed');
        expect(generation.textsB.en['sms.text']).toBe('');
        expect(generation.result.value).toBeNull();
    });

    it('does not let a cancelled correction alter a newer generation', async () => {
        const first = response();
        const second = response();
        const fetch = vi.fn().mockResolvedValueOnce(first.response).mockResolvedValueOnce(second.response);
        vi.stubGlobal('fetch', fetch);
        const generation = useCampaignGeneration();
        const old = generation.generate('Old');
        first.send({ type: 'repairing', stage: 'segment', attempt: 1, limit: 2 });
        await vi.waitFor(() => expect(generation.repair.value?.attempt).toBe(1));
        generation.cancel();

        const current = generation.generate('New');
        first.send({ type: 'repairing', stage: 'content', attempt: 2, limit: 2 });
        first.send({ type: 'done', campaign: { id: 99, revision: 1 } });
        first.close();
        await old;
        expect(generation.result.value).toBeNull();
        expect(generation.repair.value).toBeNull();

        second.send({ type: 'audience', rule: {}, summary: ['Ankara'], counts: {} });
        second.send({ type: 'delta', language: 'tr', field: 'sms.text', text: 'Yeni' });
        second.close();
        await current;
        expect(generation.audience.value?.summary).toEqual(['Ankara']);
        expect(generation.texts.tr['sms.text']).toBe('Yeni');
        expect(generation.result.value).toBeNull();
    });
});

import { afterEach, describe, expect, it, vi } from 'vitest';
import { api } from '@/lib/api';

function answer(status: number, body: string): void {
    vi.stubGlobal(
        'fetch',
        vi.fn(async () => new Response(body, { status, headers: { 'Content-Type': 'application/json' } })),
    );
}

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('api', () => {
    it('returns the data of a complete answer', async () => {
        answer(200, '{"data":{"id":7}}');
        expect(await api('GET', '/api/x')).toEqual({ ok: true, status: 200, data: { id: 7 } });
    });

    it('does not take a 200 whose body broke off for a success: the outcome is unknown', async () => {
        const full = JSON.stringify({ data: { id: 7, status: 'approved', approved_revision: 2 } });
        answer(200, full.slice(0, full.length / 2));

        const result = await api('POST', '/api/x', {});

        expect(result.ok).toBe(false);
        expect(result.ok ? null : [result.status, result.error.code]).toEqual([200, 'unreadable_answer']);
    });

    it('does not take a 200 without data for a success either', async () => {
        answer(200, '{}');

        const result = await api('GET', '/api/x');

        expect(result.ok ? null : result.error.code).toBe('unreadable_answer');
    });

    it('keeps the error and the campaign of a refusal', async () => {
        answer(409, '{"message":"Kampanya zaten onaylandı.","code":"already_approved","campaign":{"id":7}}');

        const result = await api('POST', '/api/x', {});

        expect(result.ok ? null : [result.status, result.error.code, result.error.campaign]).toEqual([
            409,
            'already_approved',
            { id: 7 },
        ]);
    });
});

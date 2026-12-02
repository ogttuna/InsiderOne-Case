// The mock provider on its own (DECISIONS.md §17), on a throw-away store and a local port. Run by `make test`.
import { mkdtempSync, rmSync } from 'node:fs';
import { request } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, describe, expect, it } from 'vitest';
import { createProvider } from './provider.mjs';

const dirs = [];
const running = [];

async function start({ file, ...options } = {}) {
    if (file === undefined) {
        const dir = mkdtempSync(join(tmpdir(), 'mock-provider-'));
        dirs.push(dir);
        file = join(dir, 'provider.sqlite');
    }
    const provider = createProvider({ file, ...options });
    await new Promise((resolve) => provider.server.listen(0, '127.0.0.1', resolve));
    running.push(provider);
    return { provider, file, url: `http://127.0.0.1:${provider.server.address().port}` };
}

const sms = (to = '+905551112233', text = 'Merhaba Ayşe') => ({ to, text, metadata: { campaign_id: 7 } });

function post(url, channel, key, body) {
    return fetch(`${url}/v1/${channel}`, {
        method: 'POST',
        headers: { 'content-type': 'application/json', ...(key === null ? {} : { 'idempotency-key': key }) },
        body: JSON.stringify(body),
    });
}

afterEach(async () => {
    await Promise.all(running.splice(0).map((provider) => provider.close()));
    for (const dir of dirs.splice(0)) rmSync(dir, { recursive: true, force: true });
});

describe('the mock provider', () => {
    it('accepts a message once per key, also after a restart', async () => {
        const first = await start();
        const accepted = await (await post(first.url, 'sms', 'key-1', sms())).json();
        const again = await (await post(first.url, 'sms', 'key-1', sms())).json();
        expect(accepted).toMatchObject({ status: 'accepted', duplicate: false });
        expect(again).toEqual({ ...accepted, duplicate: true });
        await first.provider.close();
        running.splice(running.indexOf(first.provider), 1);

        const restarted = await start({ file: first.file });
        const afterRestart = await (await post(restarted.url, 'sms', 'key-1', sms())).json();
        expect(afterRestart).toEqual({ ...accepted, duplicate: true });
        const list = await (await fetch(`${restarted.url}/v1/messages?campaign_id=7`)).json();
        expect(list.data.map((message) => [message.idempotency_key, message.to, message.body])).toEqual([
            ['key-1', '+905551112233', 'Merhaba Ayşe'],
        ]);
    });

    it('can store a message and lose the answer; the lookup and a resend then find the one stored message', async () => {
        const { provider, url } = await start({ random: () => 0 });
        provider.settings.lose_rate = 1;

        await expect(post(url, 'sms', 'key-lost', sms())).rejects.toThrow();
        provider.settings.lose_rate = 0;

        const found = await fetch(`${url}/v1/sms/key-lost`);
        expect(found.status).toBe(200);
        expect((await fetch(`${url}/v1/email/key-lost`)).status).toBe(404);
        expect(await (await post(url, 'sms', 'key-lost', sms())).json()).toMatchObject({ duplicate: true });
        expect(provider.store.list()).toHaveLength(1);
    });

    it('answers failures like a real provider: 429 with Retry-After, 503, and permanent 4xx', async () => {
        const { provider, url } = await start({ random: () => 0 });

        provider.settings.rate_limited_rate = 1;
        provider.settings.retry_after_seconds = 3;
        const limited = await post(url, 'sms', 'k', sms());
        expect([limited.status, limited.headers.get('retry-after')]).toEqual([429, '3']);
        provider.settings.rate_limited_rate = 0;

        provider.settings.fail_rate = 1;
        expect((await post(url, 'sms', 'k', sms())).status).toBe(503);
        expect((await fetch(`${url}/v1/sms/k`)).status).toBe(503);
        provider.settings.fail_rate = 0;

        expect((await post(url, 'sms', 'k', sms('12345'))).status).toBe(422);
        expect((await post(url, 'sms', null, sms())).status).toBe(400);
        provider.settings.reject_rate = 1;
        expect(await (await post(url, 'sms', 'k', sms())).json()).toMatchObject({ error: 'rejected' });
        provider.settings.reject_rate = 0;

        expect((await post(url, 'sms', 'k', sms())).status).toBe(202);
        expect(await (await post(url, 'sms', 'k', sms(undefined, 'Başka metin'))).json()).toMatchObject({
            error: 'idempotency_key_reused',
        });

        // A key it accepted is answered with that acceptance, never refused.
        provider.settings.reject_rate = 1;
        expect(await (await post(url, 'sms', 'k', sms())).json()).toMatchObject({
            status: 'accepted',
            duplicate: true,
        });
        expect(provider.store.list()).toHaveLength(1);
    });

    it('accepts the longest texts the app allows, however the client encodes them', async () => {
        const { url } = await start();
        // 40 family emoji (one character each on screen) and 12,000 "ğ": what the campaign screen accepts.
        const subject = '👨‍👩‍👧‍👦'.repeat(40);
        const body = 'ğ'.repeat(12_000);
        const email = { to: 'ayse@example.com', subject, body, metadata: { campaign_id: 9 } };

        // Like PHP's json_encode: every non-ASCII UTF-16 unit as \uXXXX, about 72 KB here.
        const escaped = JSON.stringify(email).replace(
            /[\u0080-\uffff]/gu,
            (c) => `\\u${c.charCodeAt(0).toString(16).padStart(4, '0')}`,
        );
        expect(escaped.length).toBeGreaterThan(64 * 1024);
        const first = await fetch(`${url}/v1/email`, {
            method: 'POST',
            headers: { 'content-type': 'application/json', 'idempotency-key': 'long-1' },
            body: escaped,
        });
        expect(first.status).toBe(202);

        // Raw UTF-8, arriving in two pieces that split one "ğ" between them.
        const bytes = Buffer.from(JSON.stringify(email), 'utf8');
        const cut = bytes.indexOf(Buffer.from('ğ', 'utf8')) + 1;
        const status = await new Promise((resolve, reject) => {
            const req = request(
                `${url}/v1/email`,
                { method: 'POST', headers: { 'content-type': 'application/json', 'idempotency-key': 'long-2' } },
                (res) => resolve(res.statusCode),
            );
            req.on('error', reject);
            req.write(bytes.subarray(0, cut));
            setTimeout(() => req.end(bytes.subarray(cut)), 50);
        });
        expect(status).toBe(202);

        const list = await (await fetch(`${url}/v1/messages?campaign_id=9`)).json();
        expect(list.data.map((message) => [message.subject === subject, message.body === body])).toEqual([
            [true, true],
            [true, true],
        ]);
    });

    it('limits calls per channel and reports the most calls that arrived within one second', async () => {
        let clock = 10_000;
        const { url } = await start({ now: () => clock, settings: { limit_per_second: 3 } });

        const statuses = [];
        for (const t of [0, 300, 600, 900, 1300, 2400]) {
            clock = 10_000 + t;
            statuses.push((await post(url, 'sms', `k-${t}`, sms())).status);
        }
        await post(url, 'email', 'e-1', { to: 'ayse@example.com', subject: 'Konu', body: 'Gövde' });

        // The call at 900 is the 4th within one second and is refused; at 1300 the window holds 600, 900 and 1300.
        // Refused calls still count as calls that arrived.
        expect(statuses).toEqual([202, 202, 202, 429, 202, 202]);
        const stats = await (await fetch(`${url}/_stats`)).json();
        expect(stats.sms).toMatchObject({ calls: 6, accepted: 5, max_calls_in_one_second: 4 });
        expect(stats.email).toMatchObject({ calls: 1, accepted: 1, max_calls_in_one_second: 1 });
        expect(stats.over_limit).toBe(1);
    });
});

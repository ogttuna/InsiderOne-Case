// Mock SMS / email provider (DECISIONS.md §17). Behaves like a small real provider: one endpoint per channel,
// an Idempotency-Key per message, a status lookup by that key, its own rate limit, and failures that can be
// switched on to exercise the sender's retries (R-23).
//
//   POST /v1/sms    {to, text, metadata}            Idempotency-Key: <key>  → 202 {id, status: "accepted", duplicate}
//   POST /v1/email  {to, subject, body, metadata}   Idempotency-Key: <key>  → 202 …
//   GET  /v1/sms/<key>, /v1/email/<key>            → 200 the accepted message, or 404: was it accepted?
//   GET  /v1/messages?campaign_id=&channel=&limit=  → accepted messages (to check what arrived)
//   GET  /_stats[?campaign_id=]                     → per channel: calls, answers, accepted, most calls in 1 s
//   GET  /_control, PUT /_control {…}               → failure settings (local use: the port is bound to 127.0.0.1)
//   GET  /health
//
// Failures, each a probability between 0 and 1 (environment variables or PUT /_control):
//   rate_limited_rate  429 with Retry-After: retry_after_seconds
//   fail_rate          503 (also for status lookups)
//   slow_rate          waits slow_ms before handling the message (the sender times out; the message is accepted)
//   lose_rate          accepts and stores the message, then drops the connection without answering
//   reject_rate        422: a permanent refusal
// limit_per_second: more calls than this within one second on a channel get 429 (the provider's own limit).
import { createServer } from 'node:http';
import { setTimeout as sleep } from 'node:timers/promises';
import { openStore } from './store.mjs';

export const DEFAULT_SETTINGS = {
    rate_limited_rate: 0,
    retry_after_seconds: 1,
    fail_rate: 0,
    slow_rate: 0,
    slow_ms: 5000,
    lose_rate: 0,
    reject_rate: 0,
    limit_per_second: 100,
};

const CHANNELS = ['sms', 'email'];
const MAX_BODY_BYTES = 1024 * 1024;
const ADDRESS = { sms: /^\+[1-9]\d{7,14}$/, email: /^[^@\s]+@[^@\s]+\.[^@\s]+$/ };

export function settingsFromEnv(env) {
    const settings = {};
    for (const key of Object.keys(DEFAULT_SETTINGS)) {
        const value = env[`PROVIDER_${key.toUpperCase()}`];
        if (value !== undefined && value !== '') settings[key] = Number(value);
    }
    return settings;
}

export function createProvider({ file, settings = {}, now = () => Date.now(), random = Math.random, log = () => {} }) {
    const store = openStore(file);
    const current = { ...DEFAULT_SETTINGS, ...settings };
    const recent = { sms: [], email: [] };
    let overLimit = 0;

    const chance = (rate) => rate > 0 && random() < rate;

    /** Counts the call against the provider's own per-channel limit; true when it is over. */
    function overOwnLimit(channel, t) {
        const window = recent[channel];
        while (window.length && t - window[0] >= 1000) window.shift();
        window.push(t);
        if (window.length > current.limit_per_second) {
            overLimit++;
            return true;
        }
        return false;
    }

    function json(res, status, body, headers = {}) {
        res.writeHead(status, { 'content-type': 'application/json', ...headers });
        res.end(JSON.stringify(body));
    }

    // The app allows 20,000 characters per text; JSON-escaped that is at most 240 KB per field. Bytes are counted and
    // joined before decoding, so a character split between two chunks stays whole.
    async function readJson(req) {
        const chunks = [];
        let size = 0;
        for await (const chunk of req) {
            size += chunk.length;
            if (size > MAX_BODY_BYTES) throw new Error('body too large');
            chunks.push(chunk);
        }
        const raw = Buffer.concat(chunks).toString('utf8');
        return raw === '' ? {} : JSON.parse(raw);
    }

    async function send(req, res, channel) {
        const t = now();
        const call = store.logCall(channel, 'send', t);
        const answer = (status, body, headers) => {
            store.logStatus(call, status);
            log(`${channel} send ${status}${body.duplicate ? ' duplicate' : ''} ${body.error ?? ''}`.trim());
            json(res, status, body, headers);
        };

        if (overOwnLimit(channel, t)) {
            return answer(
                429,
                { error: 'rate_limited', message: 'Saniyede en fazla izin verilen çağrı aşıldı.' },
                { 'retry-after': '1' },
            );
        }
        if (chance(current.rate_limited_rate)) {
            return answer(
                429,
                { error: 'rate_limited', message: 'Yoğunluk (simülasyon).' },
                { 'retry-after': String(current.retry_after_seconds) },
            );
        }
        if (chance(current.fail_rate)) {
            return answer(503, { error: 'unavailable', message: 'Geçici hata (simülasyon).' });
        }

        const key = req.headers['idempotency-key'];
        let input;
        try {
            input = await readJson(req);
        } catch {
            return answer(400, { error: 'invalid_json', message: 'Gövde geçerli JSON değil.' });
        }
        const text = channel === 'sms' ? input.text : input.body;
        if (typeof key !== 'string' || key === '') {
            return answer(400, { error: 'missing_idempotency_key', message: 'Idempotency-Key başlığı gerekli.' });
        }
        if (typeof input.to !== 'string' || !ADDRESS[channel].test(input.to)) {
            return answer(422, { error: 'invalid_recipient', message: `Geçersiz alıcı adresi: ${String(input.to)}` });
        }
        if (
            typeof text !== 'string' ||
            text.trim() === '' ||
            (channel === 'email' && typeof input.subject !== 'string')
        ) {
            return answer(422, { error: 'invalid_content', message: 'Mesaj içeriği eksik.' });
        }
        // A key accepted before is answered with that acceptance below, never refused or delayed (idempotency).
        const known = store.find(key, channel) !== null;
        if (!known && chance(current.reject_rate)) {
            return answer(422, { error: 'rejected', message: 'Alıcı reddedildi (simülasyon).' });
        }
        if (!known && chance(current.slow_rate)) {
            await sleep(current.slow_ms);
        }

        const result = store.accept(
            {
                key,
                channel,
                to: input.to,
                subject: channel === 'email' ? input.subject : null,
                body: text,
                metadata: typeof input.metadata === 'object' && input.metadata !== null ? input.metadata : {},
            },
            new Date(now()),
        );
        if (result.conflict) {
            return answer(422, {
                error: 'idempotency_key_reused',
                message: 'Bu anahtar başka bir içerikle kullanılmış.',
            });
        }
        if (chance(current.lose_rate)) {
            store.logStatus(call, 0);
            log(`${channel} send accepted, answer lost`);
            req.socket.destroy();
            return;
        }
        return answer(202, { id: result.record.id, status: 'accepted', duplicate: result.duplicate });
    }

    function lookup(res, channel, key) {
        const t = now();
        const call = store.logCall(channel, 'lookup', t);
        const answer = (status, body, headers) => {
            store.logStatus(call, status);
            json(res, status, body, headers);
        };
        if (overOwnLimit(channel, t)) {
            return answer(429, { error: 'rate_limited' }, { 'retry-after': '1' });
        }
        if (chance(current.fail_rate)) {
            return answer(503, { error: 'unavailable', message: 'Geçici hata (simülasyon).' });
        }
        const record = store.find(key, channel);
        return record === null
            ? answer(404, { error: 'not_found', message: 'Bu anahtarla kabul edilmiş mesaj yok.' })
            : answer(200, { ...record, status: 'accepted' });
    }

    async function handle(req, res) {
        const url = new URL(req.url, 'http://provider');
        const parts = url.pathname.split('/').filter(Boolean);

        if (req.method === 'GET' && url.pathname === '/health') return json(res, 200, { status: 'ok' });
        if (parts[0] === 'v1' && CHANNELS.includes(parts[1])) {
            if (req.method === 'POST' && parts.length === 2) return send(req, res, parts[1]);
            if (req.method === 'GET' && parts.length === 3) return lookup(res, parts[1], decodeURIComponent(parts[2]));
        }
        if (req.method === 'GET' && url.pathname === '/v1/messages') {
            const channel = url.searchParams.get('channel');
            return json(res, 200, {
                data: store.list({
                    campaignId: url.searchParams.get('campaign_id'),
                    channel: CHANNELS.includes(channel) ? channel : null,
                    limit: Number(url.searchParams.get('limit') ?? 1000),
                }),
            });
        }
        if (req.method === 'GET' && url.pathname === '/_stats') {
            return json(res, 200, {
                ...store.stats({ campaignId: url.searchParams.get('campaign_id') }),
                over_limit: overLimit,
            });
        }
        if (url.pathname === '/_control') {
            if (req.method === 'PUT') {
                const input = await readJson(req);
                for (const key of Object.keys(DEFAULT_SETTINGS)) {
                    if (typeof input[key] === 'number') current[key] = input[key];
                }
                log(`settings ${JSON.stringify(current)}`);
            }
            return json(res, 200, current);
        }
        return json(res, 404, { error: 'not_found' });
    }

    const server = createServer((req, res) => {
        handle(req, res).catch((error) => {
            log(`error ${error.message}`);
            if (!res.headersSent) json(res, 500, { error: 'internal', message: error.message });
        });
    });

    return {
        server,
        store,
        settings: current,
        close: () =>
            new Promise((resolve) => {
                server.closeAllConnections?.();
                server.close(() => {
                    store.close();
                    resolve();
                });
            }),
    };
}

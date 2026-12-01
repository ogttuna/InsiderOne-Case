// Local stand-in for the Claude Messages API, used by the Stage 3 streaming experiment (docs/PLAN.md).
//
// POST /v1/messages with `stream: true` answers with the same server-sent events as the real API (message_start,
// content_block_delta, message_stop, ...), so the answer travels through the official Anthropic SDK. No real API
// is called and nothing is billed. If the last user message contains "#drop", the connection is closed halfway
// through the answer, without message_stop.
//
// Run with: docker compose --profile experiments up -d fake-anthropic   (reachable as http://fake-anthropic:8080)
import { createServer } from 'node:http';
import { setTimeout as sleep } from 'node:timers/promises';

const PORT = Number(process.env.PORT ?? 8080);
const CHUNK_DELAY_MS = Number(process.env.CHUNK_DELAY_MS ?? 120);
const ANSWER =
    'Merhaba {{first_name}}! Sepetinde seni bekleyen ürünler var. Bugüne özel %30 indirimle siparişini şimdi ' +
    'tamamla; İstanbul içi teslimat bizden. Fırsat gece yarısı bitiyor, kaçırma!';
// Word-sized pieces, roughly like the deltas the real API sends.
const CHUNKS = ANSWER.split(/(?<=\s)/u);

const log = (...parts) => console.log(new Date().toISOString(), ...parts);
const send = (res, event, data) => res.write(`event: ${event}\ndata: ${JSON.stringify(data)}\n\n`);

createServer(async (req, res) => {
    if (req.method !== 'POST' || !req.url.startsWith('/v1/messages')) {
        res.writeHead(404, { 'content-type': 'application/json' });
        res.end(JSON.stringify({ type: 'error', error: { type: 'not_found_error', message: 'Not found' } }));
        return;
    }

    let raw = '';
    for await (const part of req) raw += part;
    const request = JSON.parse(raw || '{}');
    const lastUser = [...(request.messages ?? [])].reverse().find((message) => message.role === 'user');
    const prompt = typeof lastUser?.content === 'string' ? lastUser.content : JSON.stringify(lastUser?.content ?? '');
    const scenario = prompt.includes('#drop') ? 'drop' : 'normal';
    const id = `msg_fake_${Date.now()}`;

    if (request.stream !== true) {
        res.writeHead(400, { 'content-type': 'application/json' });
        res.end(JSON.stringify({ type: 'error', error: { type: 'invalid_request_error', message: 'Only stream: true is supported' } }));
        return;
    }

    log(`${id} request: scenario=${scenario}, model=${request.model}`);
    res.writeHead(200, { 'content-type': 'text/event-stream', 'cache-control': 'no-cache', 'request-id': `req_${id}` });

    let sent = 0;
    let finished = false;
    res.on('close', () => {
        if (!finished) log(`${id} connection closed after ${sent}/${CHUNKS.length} chunks`);
    });

    send(res, 'message_start', {
        type: 'message_start',
        message: {
            id,
            type: 'message',
            role: 'assistant',
            model: request.model,
            content: [],
            stop_reason: null,
            stop_sequence: null,
            usage: { input_tokens: 25, output_tokens: 1 },
        },
    });
    send(res, 'content_block_start', { type: 'content_block_start', index: 0, content_block: { type: 'text', text: '' } });
    send(res, 'ping', { type: 'ping' });

    for (const text of CHUNKS) {
        await sleep(CHUNK_DELAY_MS);
        if (res.destroyed) return;
        if (scenario === 'drop' && sent === Math.floor(CHUNKS.length / 2)) {
            log(`${id} dropping the connection on purpose after ${sent}/${CHUNKS.length} chunks`);
            res.socket.destroy();
            return;
        }
        send(res, 'content_block_delta', { type: 'content_block_delta', index: 0, delta: { type: 'text_delta', text } });
        sent++;
    }

    send(res, 'content_block_stop', { type: 'content_block_stop', index: 0 });
    send(res, 'message_delta', {
        type: 'message_delta',
        delta: { stop_reason: 'end_turn', stop_sequence: null },
        usage: { output_tokens: CHUNKS.length },
    });
    send(res, 'message_stop', { type: 'message_stop' });
    finished = true;
    res.end();
    log(`${id} completed: ${sent} chunks`);
}).listen(PORT, () => log(`fake Claude API listening on :${PORT}`));

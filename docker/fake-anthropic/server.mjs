// Local stand-in for the Claude Messages API: the mock LLM (DECISIONS.md §15). The app reaches it through the
// official Anthropic SDK exactly as it would reach the real API; nothing is sent to the real API or billed.
//
// POST /v1/messages answers in the real API's format: a JSON message, or with `stream: true` the same server-sent
// events (message_start, content_block_delta, message_stop, ...). Which answer it gives depends on the task named
// in the system prompt ("# Task: audience rule", "# Task: message drafts" or "# Task: A/B message drafts") and on
// the brief in <brief>…</brief>;
// see answers.mjs. Fields it does not need (output_config with the JSON schema and effort) are ignored.
//
// GET /calls lists the latest calls and how each ended, for end-to-end tests that check whether the app stopped a
// call (e.g. after the browser left the page): an audience call is `answered`; a drafts stream `completed`,
// `closed` (by the app, after `sent` of `total` pieces) or `dropped` (on purpose, #drop).
//
// Part of the normal stack (`make up`), reachable inside Docker as http://fake-anthropic:8080.
import { createServer } from 'node:http';
import { setTimeout as sleep } from 'node:timers/promises';
import { draftAnswer, segmentAnswer } from './answers.mjs';

const PORT = Number(process.env.PORT ?? 8080);
const CHUNK_DELAY_MS = Number(process.env.CHUNK_DELAY_MS ?? 60);
const ANSWER_DELAY_MS = Number(process.env.ANSWER_DELAY_MS ?? 400);
const SLOW_ANSWER_DELAY_MS = 3000;

// The latest calls (GET /calls), oldest first.
const calls = [];
function track(call) {
    calls.push(call);
    if (calls.length > 100) calls.shift();
    return call;
}

const log = (...parts) => console.log(new Date().toISOString(), ...parts);
const send = (res, event, data) => res.write(`event: ${event}\ndata: ${JSON.stringify(data)}\n\n`);

function json(res, status, body) {
    res.writeHead(status, { 'content-type': 'application/json' });
    res.end(JSON.stringify(body));
}

const textOf = (content) =>
    typeof content === 'string' ? content : (content ?? []).map((block) => block.text ?? '').join('');

function message(id, model, text, stopReason) {
    return {
        id,
        type: 'message',
        role: 'assistant',
        model,
        content: text === null ? [] : [{ type: 'text', text }],
        stop_reason: stopReason,
        stop_sequence: null,
        usage: { input_tokens: 25, output_tokens: 1 },
    };
}

async function streamDraft(res, id, request, text, ending, call) {
    // Word-sized pieces like the real API's deltas; splitting a string with the u flag never cuts a character.
    const chunks = text.split(/(?<=\s)/u);
    const cutAt = Math.floor(chunks.length / 2);
    let sent = 0;
    let finished = false;
    call.total = chunks.length;
    res.on('close', () => {
        if (!finished && call.state === 'streaming') {
            Object.assign(call, { state: 'closed', sent });
            log(`${id} connection closed after ${sent}/${chunks.length} chunks`);
        }
    });

    res.writeHead(200, { 'content-type': 'text/event-stream', 'cache-control': 'no-cache', 'request-id': `req_${id}` });
    send(res, 'message_start', { type: 'message_start', message: message(id, request.model, null, null) });
    send(res, 'content_block_start', {
        type: 'content_block_start',
        index: 0,
        content_block: { type: 'text', text: '' },
    });
    send(res, 'ping', { type: 'ping' });

    for (const [index, piece] of chunks.entries()) {
        await sleep(CHUNK_DELAY_MS);
        if (res.destroyed) return;
        if (ending !== 'complete' && index === cutAt) {
            if (ending === 'drop') {
                Object.assign(call, { state: 'dropped', sent });
                log(`${id} dropping the connection on purpose after ${sent}/${chunks.length} chunks`);
                res.socket.destroy();
                return;
            }
            break; // max_tokens: the answer stops here but the stream ends properly
        }
        send(res, 'content_block_delta', {
            type: 'content_block_delta',
            index: 0,
            delta: { type: 'text_delta', text: piece },
        });
        sent++;
    }

    send(res, 'content_block_stop', { type: 'content_block_stop', index: 0 });
    send(res, 'message_delta', {
        type: 'message_delta',
        delta: { stop_reason: ending === 'max_tokens' ? 'max_tokens' : 'end_turn', stop_sequence: null },
        usage: { output_tokens: sent },
    });
    send(res, 'message_stop', { type: 'message_stop' });
    finished = true;
    Object.assign(call, { state: 'completed', sent });
    res.end();
    log(`${id} completed: ${sent} chunks, ending=${ending}`);
}

createServer(async (req, res) => {
    if (req.method === 'GET' && req.url === '/calls') {
        json(res, 200, calls);
        return;
    }

    if (req.method !== 'POST' || !req.url.startsWith('/v1/messages')) {
        json(res, 404, { type: 'error', error: { type: 'not_found_error', message: 'Not found' } });
        return;
    }

    let raw = '';
    for await (const part of req) raw += part;
    const request = JSON.parse(raw || '{}');
    const system = textOf(request.system);
    const lastUser = [...(request.messages ?? [])].reverse().find((entry) => entry.role === 'user');
    const brief = /<brief>\n?([\s\S]*?)\n?<\/brief>/u.exec(textOf(lastUser?.content))?.[1] ?? '';
    const feedback = /<validation_feedback>\n?([\s\S]*?)\n?<\/validation_feedback>/u.exec(
        textOf(lastUser?.content),
    )?.[1];
    const repair = feedback ? JSON.parse(feedback).attempt : 0;
    const id = `msg_fake_${Date.now()}`;

    if (system.includes('# Task: audience rule') && request.stream !== true) {
        // The application supplies its current city list in this task's system prompt. Do not accept an
        // invented city merely because it has a familiar suffix; missing context means no known cities.
        const cities = /Valid cities: ([^\n]+)\./u.exec(system)?.[1].split(', ').filter(Boolean) ?? [];
        const answer = segmentAnswer(brief, { repair, cities });
        const call = track({ id, task: 'audience', brief, repair, state: 'thinking' });
        log(`${id} audience rule: ${answer.status}`);
        await sleep(brief.includes('#slow-audience') ? SLOW_ANSWER_DELAY_MS : ANSWER_DELAY_MS);
        json(res, 200, message(id, request.model, JSON.stringify(answer), 'end_turn'));
        call.state = 'answered';
        return;
    }

    const ab = system.includes('# Task: A/B message drafts');
    if ((ab || system.includes('# Task: message drafts')) && request.stream === true) {
        const audience = /<audience>\n?([\s\S]*?)\n?<\/audience>/u.exec(textOf(lastUser?.content))?.[1] ?? '';
        const cities = [...audience.matchAll(/^Şehir: (.+)$/gmu)].map((match) => match[1]);
        const { text, ending } = draftAnswer(brief, { ab, repair, cities });
        const call = track({ id, task: 'drafts', brief, repair, state: 'streaming', sent: 0, total: null });
        log(`${id} message drafts${ab ? ' (A/B)' : ''}: ending=${ending}`);
        await streamDraft(res, id, request, text, ending, call);
        return;
    }

    json(res, 400, {
        type: 'error',
        error: {
            type: 'invalid_request_error',
            message: 'The fake service only knows the audience-rule and message-draft tasks.',
        },
    });
}).listen(PORT, () => log(`fake Claude API listening on :${PORT}`));

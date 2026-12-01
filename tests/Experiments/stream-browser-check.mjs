// Stage 3 experiment (docs/PLAN.md): opens the streaming experiment page in a real headless Chrome and records
// what the user sees, with timestamps. Dependency-free: Chrome DevTools Protocol over Node's built-in WebSocket.
//
// Usage (from the repository root, with the app and the fake Claude API running):
//   node tests/Experiments/stream-browser-check.mjs <normal|drop|cancel|server-restart> [base-url]
//
//   normal          the answer streams in; meanwhile /up and / are requested from the same browser
//   drop            the fake Claude API closes the connection halfway; the page must show an error, not "done"
//   cancel          the user cancels halfway; the page shows "cancelled" (the fake API log shows the upstream close)
//   server-restart  the app server is restarted mid-stream; the page must show an error, not "done"
import { execFile, spawn } from 'node:child_process';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { setTimeout as sleep } from 'node:timers/promises';
import { promisify } from 'node:util';

const scenario = process.argv[2] ?? 'normal';
const baseUrl = process.argv[3] ?? 'http://localhost:8000';
const port = 9300 + Math.floor(Math.random() * 600);
const FULL_TEXT_END = 'kaçırma!';

const profile = await mkdtemp(join(tmpdir(), 'stream-check-'));
const chrome = spawn(
    process.env.CHROME_BIN ?? 'google-chrome',
    ['--headless=new', `--remote-debugging-port=${port}`, `--user-data-dir=${profile}`, '--no-first-run', 'about:blank'],
    { stdio: 'ignore' },
);

function connect(url) {
    const socket = new WebSocket(url);
    const pending = new Map();
    let nextId = 0;
    socket.addEventListener('message', ({ data }) => {
        const message = JSON.parse(data);
        const waiter = pending.get(message.id);
        if (!waiter) return;
        pending.delete(message.id);
        if (message.error) waiter.reject(new Error(message.error.message));
        else waiter.resolve(message.result);
    });
    const send = (method, params = {}) =>
        new Promise((resolve, reject) => {
            const id = ++nextId;
            pending.set(id, { resolve, reject });
            socket.send(JSON.stringify({ id, method, params }));
        });
    return new Promise((resolve, reject) => {
        socket.addEventListener('open', () => resolve({ send, close: () => socket.close() }));
        socket.addEventListener('error', reject);
    });
}

const button = scenario === 'drop' ? 'start-drop' : 'start-normal';
// Installed in the page: records every change of the output text and of the status line, relative to the click.
const install = `(() => {
    const output = document.querySelector('[data-testid=stream-output]');
    const status = document.querySelector('[data-testid=stream-status]');
    const t0 = performance.now();
    const ms = () => Math.round(performance.now() - t0);
    window.__exp = { samples: [], statuses: [], probes: [] };
    new MutationObserver(() => window.__exp.samples.push([ms(), output.textContent.length]))
        .observe(output, { childList: true, characterData: true, subtree: true });
    new MutationObserver(() => window.__exp.statuses.push([ms(), status.dataset.status, status.textContent.trim()]))
        .observe(status, { attributes: true, childList: true, characterData: true, subtree: true });
    window.__exp.probe = async (path) => {
        const at = ms();
        const response = await fetch(path, { cache: 'no-store' });
        window.__exp.probes.push({ path, status: response.status, tookMs: ms() - at, sentAtMs: at });
    };
    document.querySelector('[data-testid=${button}]').click();
})()`;

let failed = false;
const check = (ok, label) => {
    console.log(`${ok ? 'PASS' : 'FAIL'}  ${label}`);
    if (!ok) failed = true;
};

try {
    let target;
    for (let i = 0; i < 100 && !target; i++) {
        try {
            target = await (await fetch(`http://127.0.0.1:${port}/json/new?about:blank`, { method: 'PUT' })).json();
        } catch {
            await sleep(100);
        }
    }
    const cdp = await connect(target.webSocketDebuggerUrl);
    const evaluate = async (expression) =>
        (await cdp.send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true })).result.value;

    await cdp.send('Page.navigate', { url: `${baseUrl}/experiments/stream` });
    while (!(await evaluate(`!!document.querySelector('[data-testid=${button}]')`))) await sleep(50);
    await evaluate(install);

    let restart = null;
    let triggered = false;
    const deadline = Date.now() + 30_000;
    let state;
    for (;;) {
        state = await evaluate(`({
            status: document.querySelector('[data-testid=stream-status]').dataset.status,
            length: document.querySelector('[data-testid=stream-output]').textContent.length,
        })`);
        if (!triggered && state.length > 0 && scenario === 'normal') {
            triggered = true;
            await evaluate(`Promise.all([window.__exp.probe('/up'), window.__exp.probe('/')])`);
        }
        if (!triggered && state.length > 40 && scenario === 'cancel') {
            triggered = true;
            await evaluate(`document.querySelector('[data-testid=cancel]').click()`);
        }
        if (!triggered && state.length > 40 && scenario === 'server-restart') {
            triggered = true;
            restart = promisify(execFile)('docker', ['compose', 'restart', 'app']);
        }
        if (state.status !== 'streaming' || Date.now() > deadline) break;
        await sleep(25);
    }

    const result = await evaluate(`({
        ...window.__exp,
        text: document.querySelector('[data-testid=stream-output]').textContent,
        statusLine: document.querySelector('[data-testid=stream-status]').textContent.trim(),
    })`);
    cdp.close();

    const firstText = result.samples.find(([, length]) => length > 0);
    const end = result.statuses.at(-1);
    console.log(`scenario: ${scenario}   page: ${baseUrl}/experiments/stream`);
    console.log(`     0 ms  clicked "${button}"`);
    if (firstText) console.log(`${String(firstText[0]).padStart(6)} ms  first text visible on screen (${firstText[1]} chars)`);
    for (const probe of result.probes) {
        console.log(
            `${String(probe.sentAtMs).padStart(6)} ms  GET ${probe.path} while streaming -> ${probe.status} in ${probe.tookMs} ms`,
        );
    }
    const step = Math.max(1, Math.floor(result.samples.length / 6));
    const growth = result.samples.filter((_, i) => i % step === 0 || i === result.samples.length - 1);
    console.log(`        text on screen over time (ms:chars): ${growth.map(([t, l]) => `${t}:${l}`).join('  ')}`);
    if (end) console.log(`${String(end[0]).padStart(6)} ms  status line: "${end[2]}"`);

    const statuses = result.statuses.map(([, status]) => status);
    if (scenario === 'normal') {
        check(state.status === 'completed', 'status is "completed"');
        check(result.text.endsWith(FULL_TEXT_END), 'the full answer is on screen');
        check(firstText && end && firstText[0] < end[0] / 2, 'first text appeared before half of the total time');
        check(result.probes.length === 2 && result.probes.every((p) => p.status === 200), '/up and / answered 200 meanwhile');
    } else {
        const expected = scenario === 'cancel' ? 'cancelled' : 'failed';
        check(state.status === expected, `status is "${expected}"`);
        check(!statuses.includes('completed'), 'the page never claimed the answer was completed');
        check(result.text.length > 0 && !result.text.endsWith(FULL_TEXT_END), 'only part of the answer was shown');
    }
    if (restart) {
        await restart;
        for (let i = 0; i < 120; i++) {
            if ((await fetch(`${baseUrl}/up`).catch(() => null))?.ok) break;
            await sleep(500);
        }
        console.log('        app server restarted and healthy again');
    }
} finally {
    chrome.kill('SIGKILL');
    await rm(profile, { recursive: true, force: true });
}

process.exitCode = failed ? 1 : 0;

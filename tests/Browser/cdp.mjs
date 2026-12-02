// Minimal headless Chrome driver for the browser checks: Chrome DevTools Protocol over Node's built-in WebSocket,
// no dependencies. Playwright replaces this in Stage 8.
import { spawn } from 'node:child_process';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { setTimeout as sleep } from 'node:timers/promises';

function connect(url) {
    const socket = new WebSocket(url);
    const pending = new Map();
    const listeners = new Map();
    let nextId = 0;
    socket.addEventListener('message', ({ data }) => {
        const message = JSON.parse(data);
        if (message.method !== undefined) {
            for (const listener of listeners.get(message.method) ?? []) listener(message.params);
            return;
        }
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
    const on = (method, listener) => listeners.set(method, [...(listeners.get(method) ?? []), listener]);
    return new Promise((resolve, reject) => {
        socket.addEventListener('open', () => resolve({ send, on, close: () => socket.close() }));
        socket.addEventListener('error', reject);
    });
}

/**
 * Starts headless Chrome with a throw-away profile. `newPage()` opens a tab (all tabs share the profile, like tabs
 * of one browser window); `stop()` closes Chrome and removes the profile.
 */
export async function launchChrome() {
    const port = 9300 + Math.floor(Math.random() * 600);
    const profile = await mkdtemp(join(tmpdir(), 'browser-check-'));
    const chrome = spawn(
        process.env.CHROME_BIN ?? 'google-chrome',
        ['--headless=new', `--remote-debugging-port=${port}`, `--user-data-dir=${profile}`, '--no-first-run', 'about:blank'],
        { stdio: 'ignore' },
    );

    async function newPage() {
        let target;
        for (let i = 0; i < 100 && !target; i++) {
            try {
                target = await (await fetch(`http://127.0.0.1:${port}/json/new?about:blank`, { method: 'PUT' })).json();
            } catch {
                await sleep(100);
            }
        }
        const cdp = await connect(target.webSocketDebuggerUrl);
        await cdp.send('Page.enable');
        // Accept "leave page?" dialogs, so a check can never hang on one.
        cdp.on('Page.javascriptDialogOpening', () => void cdp.send('Page.handleJavaScriptDialog', { accept: true }));

        const evaluate = async (expression) => {
            const { result, exceptionDetails } = await cdp.send('Runtime.evaluate', {
                expression,
                returnByValue: true,
                awaitPromise: true,
            });
            if (exceptionDetails) throw new Error(exceptionDetails.exception?.description ?? exceptionDetails.text);
            return result.value;
        };

        return {
            evaluate,
            async navigate(url, readySelector) {
                await cdp.send('Page.navigate', { url });
                await sleep(100);
                if (readySelector !== undefined) {
                    await waitUntil(() => evaluate(`!!document.querySelector(${JSON.stringify(readySelector)})`));
                }
            },
            close: () => cdp.close(),
        };
    }

    async function stop() {
        chrome.kill();
        await sleep(200);
        await rm(profile, { recursive: true, force: true });
    }

    return { newPage, stop };
}

/** Polls until `predicate()` is truthy; returns its last value (falsy on timeout). */
export async function waitUntil(predicate, timeoutMs = 20_000) {
    const deadline = Date.now() + timeoutMs;
    for (;;) {
        const value = await predicate();
        if (value || Date.now() > deadline) return value;
        await sleep(25);
    }
}

let failed = false;

export function check(ok, label) {
    console.log(`  ${ok ? 'PASS' : 'FAIL'}  ${label}`);
    if (!ok) failed = true;
}

export function exitCode() {
    return failed ? 1 : 0;
}

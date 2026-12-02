// Stage 6 browser check (docs/PLAN.md): drives the campaign screen in a real headless Chrome against the running
// app and the mock LLM, and records what the user sees. Dependency-free: Chrome DevTools Protocol over Node's
// built-in WebSocket. Playwright replaces this in Stage 8.
//
// Usage (from the repository root, with `make up` running):
//   node tests/Browser/generation-check.mjs [base-url]
//
// Scenarios:
//   example      the example brief: audience first, then the drafts stream in, then "Tamamlandı"
//   unsupported  a brief asking for age: a clear error, no audience and no drafts
//   drop         the draft stream is cut: partial text stays visible but is marked unusable, never "Tamamlandı"
//   newer-wins   a second generation starts while the first streams: only the second one's result is shown
//   cancel       the user cancels while the drafts stream
//   refresh      the page is reloaded while the drafts stream: nothing half-made is left on screen
//   counting     Chrome counts the shared examples (tests/Fixtures/text-length.json) like the backend
import { spawn } from 'node:child_process';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { setTimeout as sleep } from 'node:timers/promises';

const baseUrl = process.argv[2] ?? 'http://localhost:8000';
const port = 9300 + Math.floor(Math.random() * 600);
const EXAMPLE =
    "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması " +
    'gönder. Samimi ama kısa olsun.';
const ANKARA =
    "Son 14 günde sepetine ürün ekleyip alışveriş yapmayan Ankara'daki kullanıcılara ücretsiz kargo hatırlatması gönder.";

const profile = await mkdtemp(join(tmpdir(), 'generation-check-'));
const chrome = spawn(
    process.env.CHROME_BIN ?? 'google-chrome',
    [
        '--headless=new',
        `--remote-debugging-port=${port}`,
        `--user-data-dir=${profile}`,
        '--no-first-run',
        'about:blank',
    ],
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

let failed = false;
const check = (ok, label) => {
    console.log(`  ${ok ? 'PASS' : 'FAIL'}  ${label}`);
    if (!ok) failed = true;
};

// Installed in the page: a timeline of what is on screen, sampled on every DOM change, relative to the click.
const RECORDER = `(() => {
    const t0 = performance.now();
    const q = (id) => document.querySelector('[data-testid=' + id + ']');
    const snapshot = () => ({
        ms: Math.round(performance.now() - t0),
        status: q('generation-status')?.dataset.status ?? null,
        audience: q('audience') !== null,
        summary: q('audience')?.querySelector('ul')?.textContent.trim() ?? '',
        sms: q('sms-text')?.textContent ?? '',
        unusable: q('draft-unusable') !== null,
    });
    window.__timeline = [snapshot()];
    new MutationObserver(() => {
        const next = snapshot();
        const last = window.__timeline.at(-1);
        if (JSON.stringify({ ...next, ms: 0 }) !== JSON.stringify({ ...last, ms: 0 })) window.__timeline.push(next);
    }).observe(document.body, { subtree: true, childList: true, characterData: true, attributes: true });
})()`;

const generate = (brief) => `(() => {
    const field = document.querySelector('[data-testid=brief]');
    field.value = ${JSON.stringify(brief)};
    field.dispatchEvent(new Event('input'));
    return new Promise((resolve) => setTimeout(() => {
        // Snapshots from this index on were taken after the click.
        window.__clickedAt = window.__timeline.length;
        document.querySelector('[data-testid=generate]').click();
        resolve(true);
    }, 0));
})()`;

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
    const state = () => evaluate('window.__timeline.at(-1)');

    async function open() {
        await cdp.send('Page.navigate', { url: baseUrl });
        while (!(await evaluate(`!!document.querySelector('[data-testid=generate]')`))) await sleep(50);
        await evaluate(RECORDER);
    }

    async function waitFor(predicate, timeoutMs = 20_000) {
        const deadline = Date.now() + timeoutMs;
        for (;;) {
            const current = await state();
            if (predicate(current) || Date.now() > deadline) return current;
            await sleep(25);
        }
    }

    const ended = (s) => ['completed', 'failed', 'cancelled'].includes(s.status);

    // example
    console.log(`example   ${baseUrl}`);
    await open();
    await evaluate(generate(EXAMPLE));
    await waitFor(ended);
    let timeline = await evaluate('window.__timeline');
    const audienceAt = timeline.find((s) => s.audience);
    const firstText = timeline.find((s) => s.sms.length > 0);
    const done = timeline.find((s) => s.status === 'completed');
    console.log(
        `    audience on screen at ${audienceAt?.ms} ms, first SMS text at ${firstText?.ms} ms, done at ${done?.ms} ms`,
    );
    const counts = await evaluate(
        `['Eşleşen','Ulaşılabilir','SMS','E-posta'].map((l) => document.querySelector('[data-testid="count-' + l + '"]').textContent)`,
    );
    const lengthLine = await evaluate(`document.querySelector('[data-testid=sms-length]').parentElement.textContent`);
    console.log(`    counts ${counts.join(' / ')}; summary "${done?.summary.replace(/\s+/g, ' ')}"`);
    console.log(`    SMS counter: "${lengthLine.replace(/\s+/g, ' ').trim()}"`);
    check(audienceAt && firstText && audienceAt.ms < firstText.ms, 'the audience is shown before the drafts start');
    check(
        firstText && done && firstText.sms.length < done.sms.length,
        'SMS text is visible before the answer is complete',
    );
    check(counts.join('/') === '258/244/171/204', 'counts match the audience endpoint (258 / 244 / 171 / 204)');
    check(!timeline.some((s) => s.unusable), 'never marked unusable');

    // unsupported
    console.log('unsupported');
    await open();
    await evaluate(generate("İstanbul'da yaşayan 30 yaş üstü kullanıcılara yeni sezon indirimini duyur."));
    let end = await waitFor(ended);
    const error = await evaluate(`document.querySelector('[data-testid=generation-error]')?.innerText ?? ''`);
    console.log(`    ${error.replace(/\n+/g, ' | ')}`);
    timeline = await evaluate('window.__timeline');
    check(end.status === 'failed' && error.includes('30 yaş üstü'), 'error names the unsupported request');
    check(!timeline.some((s) => s.audience || s.sms !== ''), 'no audience and no draft was ever shown');

    // drop
    console.log('drop');
    await open();
    await evaluate(generate(`${EXAMPLE} #drop`));
    end = await waitFor(ended);
    timeline = await evaluate('window.__timeline');
    console.log(`    ended "${end.status}" with ${end.sms.length} SMS characters on screen, unusable=${end.unusable}`);
    check(
        end.status === 'failed' && end.unusable,
        'the cut stream ends as an error and the partial draft is marked unusable',
    );
    check(!timeline.some((s) => s.status === 'completed'), '"Tamamlandı" never appears');

    // newer-wins
    console.log('newer-wins');
    await open();
    await evaluate(generate(EXAMPLE));
    await waitFor((s) => s.sms.length > 20);
    await evaluate(generate(ANKARA));
    end = await waitFor(ended);
    timeline = await evaluate('window.__timeline');
    const afterSecond = timeline.slice(await evaluate('window.__clickedAt'));
    console.log(
        `    second generation clicked at ~${afterSecond[0]?.ms} ms while the first was streaming; ` +
            `final summary "${end.summary.replace(/\s+/g, ' ')}"`,
    );
    check(end.status === 'completed' && end.summary.includes('Ankara'), 'the second generation completes and is shown');
    check(!end.sms.includes('Sepetindeki ürünler seni bekliyor'), 'the final SMS is the second one');
    check(
        !afterSecond.some((s) => s.status === 'cancelled' || s.summary.includes('İstanbul')),
        'nothing from the first one appears after the second started',
    );

    // cancel
    console.log('cancel');
    await open();
    await evaluate(generate(EXAMPLE));
    await waitFor((s) => s.sms.length > 20);
    await evaluate(`document.querySelector('[data-testid=cancel]').click()`);
    end = await waitFor(ended);
    check(end.status === 'cancelled' && end.unusable, 'cancelled, and the partial draft is marked unusable');

    // refresh
    console.log('refresh');
    await open();
    await evaluate(generate(EXAMPLE));
    await waitFor((s) => s.sms.length > 20);
    await open();
    await sleep(500);
    end = await state();
    check(
        end.status === 'idle' && !end.audience && end.sms === '',
        'after reloading mid-stream nothing half-made is on screen',
    );

    // counting
    console.log('counting');
    const examples = JSON.parse(await readFile(new URL('../Fixtures/text-length.json', import.meta.url), 'utf8'));
    const counted = await evaluate(`(${JSON.stringify(examples)}).map(({ text }) => {
        let n = 0;
        for (const _ of new Intl.Segmenter('tr', { granularity: 'grapheme' }).segment(text.normalize('NFC'))) n++;
        return n;
    })`);
    const mismatches = examples.filter((example, i) => counted[i] !== example.length).map((e) => e.note);
    check(
        mismatches.length === 0,
        `Chrome counts all ${examples.length} shared examples like the backend${mismatches.length ? ` (differs: ${mismatches.join(', ')})` : ''}`,
    );

    cdp.close();
} finally {
    chrome.kill();
    await sleep(200);
    await rm(profile, { recursive: true, force: true });
}

process.exitCode = failed ? 1 : 0;

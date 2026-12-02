// Stage 6 browser check (docs/PLAN.md): drives the generation screen in a real headless Chrome against the running
// app and the mock LLM, and records what the user sees. Dependency-free (cdp.mjs). Playwright replaces this in
// Stage 8. Since Stage 7 a finished generation continues on the saved campaign's page.
//
// Usage (from the repository root, with `make up` running):
//   node tests/Browser/generation-check.mjs [base-url]
//
// Scenarios:
//   example      the example brief: audience first, then the drafts stream in, then the saved campaign's page
//   unsupported  a brief asking for age: a clear error, no audience and no drafts
//   drop         the draft stream is cut: partial text stays visible but is marked unusable, never "Tamamlandı"
//   newer-wins   a second generation starts while the first streams: only the second one is shown and saved
//   cancel       the user cancels while the drafts stream
//   refresh      the page is reloaded while the drafts stream: nothing half-made is left on screen
//   counting     Chrome counts the shared examples (tests/Fixtures/text-length.json) like the backend
import { readFile } from 'node:fs/promises';
import { check, exitCode, launchChrome, waitUntil } from './cdp.mjs';

const baseUrl = process.argv[2] ?? 'http://localhost:8000';
const EXAMPLE =
    "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması " +
    'gönder. Samimi ama kısa olsun.';
const ANKARA =
    "Son 14 günde sepetine ürün ekleyip alışveriş yapmayan Ankara'daki kullanıcılara ücretsiz kargo hatırlatması gönder.";

// Installed in the page: a timeline of what is on screen, sampled on every DOM change, relative to the click.
const RECORDER = `(() => {
    const t0 = performance.now();
    const q = (id) => document.querySelector('[data-testid=' + id + ']');
    const snapshot = () => ({
        ms: Math.round(performance.now() - t0),
        path: location.pathname,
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

const chrome = await launchChrome();

try {
    const page = await chrome.newPage();
    const { evaluate } = page;
    const state = () => evaluate('window.__timeline.at(-1)');
    const campaigns = () => evaluate(`fetch('/api/campaigns').then((r) => r.json()).then((b) => b.data)`);
    // The list holds the latest 20 only: count what is newer than a known id instead of the list's length.
    const latestId = async () => (await campaigns())[0]?.id ?? 0;
    const newerThan = async (id) => (await campaigns()).filter((campaign) => campaign.id > id);

    async function open() {
        await page.navigate(baseUrl, '[data-testid=generate]');
        await evaluate(RECORDER);
    }

    const waitFor = (predicate, timeoutMs) =>
        waitUntil(async () => {
            const current = await state();
            return predicate(current) ? current : null;
        }, timeoutMs).then(async (found) => found ?? (await state()));

    // A completed generation leaves the composer for the saved campaign's page.
    const saved = (s) => s.path.startsWith('/campaigns/') && s.audience;
    const ended = (s) => saved(s) || ['failed', 'cancelled'].includes(s.status);

    // example
    console.log(`example   ${baseUrl}`);
    await open();
    const before = await latestId();
    await evaluate(generate(EXAMPLE));
    await waitFor(ended);
    let timeline = await evaluate('window.__timeline');
    const audienceAt = timeline.find((s) => s.audience);
    const firstText = timeline.find((s) => s.sms.length > 0);
    const done = timeline.find(saved);
    const [latest] = await campaigns();
    const finalSms = (await evaluate(`fetch('/api/campaigns/${latest.id}').then((r) => r.json())`)).data.revision.sms.text;
    console.log(
        `    audience on screen at ${audienceAt?.ms} ms, first SMS text at ${firstText?.ms} ms, ` +
            `campaign page ${done?.path} at ${done?.ms} ms`,
    );
    const counts = await evaluate(
        `['Eşleşen','Ulaşılabilir','SMS','E-posta'].map((l) => document.querySelector('[data-testid="count-' + l + '"]').textContent)`,
    );
    const lengthLine = await evaluate(`document.querySelector('[data-testid=sms-counter]').textContent`);
    console.log(`    counts ${counts.join(' / ')}; summary "${done?.summary.replace(/\s+/g, ' ')}"`);
    console.log(`    SMS counter: "${lengthLine.replace(/\s+/g, ' ').trim()}"`);
    check(audienceAt && firstText && audienceAt.ms < firstText.ms, 'the audience is shown before the drafts start');
    check(
        firstText && done && firstText.ms < done.ms && firstText.sms.length < finalSms.length,
        'SMS text is visible before the answer is complete',
    );
    check(
        done?.path === `/campaigns/${latest.id}` && (await newerThan(before)).length === 1,
        'the finished draft is saved as one new campaign and its page opens',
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
    check(
        !timeline.some((s) => s.status === 'completed' || s.path !== '/'),
        '"Tamamlandı" never appears and nothing is saved',
    );

    // newer-wins
    console.log('newer-wins');
    await open();
    const beforeRace = await latestId();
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
    const afterRace = await newerThan(beforeRace);
    check(saved(end) && end.summary.includes('Ankara'), 'the second generation completes and is shown');
    check(
        afterRace.length === 1 && afterRace[0].brief === ANKARA,
        'only the second generation was saved (the first was cut off before it finished)',
    );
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
    await new Promise((resolve) => setTimeout(resolve, 500));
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

    page.close();
} finally {
    await chrome.stop();
}

process.exitCode = exitCode();

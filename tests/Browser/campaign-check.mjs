// Stage 7 browser check (docs/PLAN.md): reviews a saved campaign in a real headless Chrome against the running app
// and the mock LLM. Dependency-free (cdp.mjs). Playwright replaces this in Stage 8.
//
// Usage (from the repository root, with `make up` running):
//   node tests/Browser/campaign-check.mjs [base-url]
//
// Scenarios:
//   reload       a generated campaign is saved: its page survives a reload
//   edit         unsaved edits block approval; the preview fills the unsaved text in with a chosen person's values
//   invalid      an SMS over 160 is flagged while typing and refused by the server; nothing is saved
//   save         a valid edit becomes revision 2 and can be approved
//   two-tabs     tab B cannot approve a revision tab A replaced, and B's save never overwrites A's newer one
//   approve      a double click approves once; afterwards nothing can be edited, in either tab
//   audience     the audience changes after it was reviewed: the same counts with other people, then a changed
//                name. Approval is refused and stays closed until the changes are reviewed; then it goes through
//                and the approved audience is stored. Uses two recipients of its own, removed at the end.
//   cross-site   pages on other origins (another port on localhost, 127.0.0.1) try to approve and edit: refused
import { execFileSync } from 'node:child_process';
import { createServer } from 'node:http';
import { check, exitCode, launchChrome, waitUntil } from './cdp.mjs';

const baseUrl = process.argv[2] ?? 'http://localhost:8000';
const EXAMPLE =
    "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması " +
    'gönder. Samimi ama kısa olsun.';

async function createCampaign() {
    const response = await fetch(`${baseUrl}/api/generations`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ brief: EXAMPLE }),
    });
    const events = (await response.text()).trim().split('\n').map((line) => JSON.parse(line));
    const done = events.at(-1);
    if (done.type !== 'done') throw new Error(`generation failed: ${JSON.stringify(done)}`);
    return done.campaign.id;
}

const getCampaign = async (id) => (await (await fetch(`${baseUrl}/api/campaigns/${id}`)).json()).data;

// SQL on the development database, for the audience scenario's own recipients only.
const sql = (query) =>
    execFileSync(
        'docker',
        ['compose', 'exec', '-T', 'db', 'sh', '-c', 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -v ON_ERROR_STOP=1 -qAt'],
        { input: query, encoding: 'utf8' },
    ).trim();
const RUN = `browser-check-${Date.now()}`;
// An İstanbul shopper who added to cart two days before the reference date and has both channels: matches the
// example rule like most of its audience.
const addShopper = (n, firstName) =>
    sql(`insert into recipients (external_ref, first_name, last_name, email, phone, city, sms_consent, email_consent, created_at, updated_at)
        values ('${RUN}-${n}', '${firstName}', 'Denemeci', '${RUN}-${n}@example.com', '+99900000999${n}', 'İstanbul', true, true, now(), now());
        insert into recipient_events (recipient_id, type, occurred_at)
        select id, 'cart_add', (select reference_date from demo_settings where id = 1)::timestamptz - interval '2 days'
        from recipients where external_ref = '${RUN}-${n}';`);
const purchase = (n) =>
    sql(`insert into recipient_events (recipient_id, type, occurred_at)
        select id, 'purchase', (select reference_date from demo_settings where id = 1)::timestamptz - interval '1 day'
        from recipients where external_ref = '${RUN}-${n}';`);

// In-page helpers.
const q = (testid) => `document.querySelector('[data-testid=${testid}]')`;
const type = (testid, value) =>
    `(() => { const el = ${q(testid)}; el.value = ${JSON.stringify(value)}; el.dispatchEvent(new Event('input', { bubbles: true })); })()`;
const click = (testid) => `${q(testid)}.click()`;
const SCREEN = `(() => {
    const q = (id) => document.querySelector('[data-testid=' + id + ']');
    return {
        status: q('campaign-state')?.dataset.status ?? null,
        revision: Number(q('campaign-state')?.dataset.revision ?? 0),
        dirty: q('dirty-state')?.dataset.dirty === 'true',
        sms: q('edit-sms')?.value ?? null,
        smsDisabled: q('edit-sms')?.disabled ?? null,
        approveDisabled: q('approve')?.disabled ?? null,
        blockers: [...document.querySelectorAll('[data-blocker]')].map((el) => el.dataset.blocker),
        notice: q('notice')?.textContent.trim() ?? '',
        noticeKind: q('notice')?.dataset.kind ?? null,
        conflict: q('conflict') !== null,
        previewSms: q('preview-sms')?.textContent ?? '',
        smsErrors: q('errors-sms')?.textContent.trim() ?? '',
        counter: q('sms-counter')?.textContent.replace(/\\s+/g, ' ').trim() ?? '',
        approved: q('approved')?.textContent.trim() ?? '',
        approvedAudience: q('approved-audience')?.textContent.replace(/\\s+/g, ' ').trim() ?? '',
        counts: [...document.querySelectorAll('[data-testid^=count-]')].map((el) => el.textContent.trim()).join('/'),
        changes: q('audience-changes')?.textContent.replace(/\\s+/g, ' ').trim() ?? null,
        added: q('audience-added')?.textContent.replace(/\\s+/g, ' ').trim() ?? '',
        removed: q('audience-removed')?.textContent.replace(/\\s+/g, ' ').trim() ?? '',
        changed: q('audience-changed')?.textContent.replace(/\\s+/g, ' ').trim() ?? '',
        changedCounts: q('audience-changes-counts')?.textContent.replace(/\\s+/g, ' ').trim() ?? '',
    };
})()`;

const chrome = await launchChrome();

try {
    const id = await createCampaign();
    const url = `${baseUrl}/campaigns/${id}`;
    const a = await chrome.newPage();
    const screen = (page) => page.evaluate(SCREEN);
    const until = (page, predicate) => waitUntil(async () => predicate(await screen(page))).then(() => screen(page));

    // reload
    console.log(`reload    campaign ${id}`);
    await a.navigate(url, '[data-testid=campaign-state]');
    let s = await until(a, (x) => x.previewSms !== '');
    const saved = await getCampaign(id);
    await a.navigate(url, '[data-testid=campaign-state]');
    const reloaded = await until(a, (x) => x.sms !== null);
    check(
        reloaded.status === 'draft' && reloaded.revision === 1 && reloaded.sms === saved.revision.sms.text,
        'after a reload the page shows the saved campaign, revision 1, with its texts',
    );

    // edit
    console.log('edit');
    const [first, second] = saved.samples;
    await a.evaluate(type('edit-sms', 'Merhaba {{first_name}}, {{city}} için %30 indirim seni bekliyor!'));
    s = await until(a, (x) => x.previewSms.includes('için %30'));
    console.log(`    preview: "${s.previewSms}"; counter: "${s.counter}"`);
    check(s.dirty && s.approveDisabled && s.blockers.includes('unsaved_changes'), 'unsaved changes block approval');
    check(
        s.previewSms === `Merhaba ${first.first_name}, ${first.city} için %30 indirim seni bekliyor!`,
        `the preview fills the unsaved text in with ${first.first_name}'s values`,
    );
    await a.evaluate(
        `(() => { const el = ${q('preview-recipient')}; el.value = '${second.id}'; el.dispatchEvent(new Event('change')); })()`,
    );
    s = await until(a, (x) => x.previewSms.includes(second.first_name));
    check(s.previewSms.startsWith(`Merhaba ${second.first_name},`), `choosing ${second.first_name} updates the preview`);

    // invalid
    console.log('invalid');
    await a.evaluate(type('edit-sms', `{{first_name}} ${'ş'.repeat(158)}`)); // over 160 for any name of 2+ letters
    s = await until(a, (x) => x.smsErrors.includes('sınır 160'));
    console.log(`    while typing: "${s.smsErrors}"`);
    check(s.smsErrors.includes('sınır 160'), 'an SMS over 160 after the values are filled in is flagged while typing');
    await a.evaluate(click('save'));
    s = await until(a, (x) => x.noticeKind === 'error');
    check(
        s.notice !== '' && (await getCampaign(id)).revision.number === 1,
        'the server refuses to save it; still revision 1',
    );

    // save
    console.log('save');
    await a.evaluate(type('edit-sms', 'Merhaba {{first_name}}, sepetindeki ürünlerde %30 indirim!'));
    await until(a, (x) => x.smsErrors === '');
    await a.evaluate(click('save'));
    s = await until(a, (x) => x.revision === 2 && !x.dirty);
    check(s.revision === 2 && s.notice.includes('Revizyon 2 kaydedildi'), 'a valid edit is saved as revision 2');
    check(!s.approveDisabled && s.blockers.length === 0, 'the saved revision can be approved');

    // two-tabs
    console.log('two-tabs');
    const b = await chrome.newPage();
    await b.navigate(url, '[data-testid=campaign-state]');
    await until(b, (x) => x.revision === 2);
    await a.evaluate(type('edit-sms', 'Sekme A: {{first_name}}, indirim seni bekliyor.'));
    await a.evaluate(click('save'));
    await until(a, (x) => x.revision === 3);
    await b.evaluate(click('approve')); // B still shows revision 2
    s = await until(b, (x) => x.noticeKind === 'warning');
    console.log(`    B: "${s.notice}"`);
    check(
        s.revision === 3 && s.sms === 'Sekme A: {{first_name}}, indirim seni bekliyor.' && (await getCampaign(id)).status === 'draft',
        'B cannot approve revision 2 after A saved revision 3, and now shows revision 3',
    );
    await b.evaluate(type('edit-sms', 'Sekme B: {{first_name}}'));
    await a.evaluate(type('edit-sms', 'Sekme A, ikinci: {{first_name}}'));
    await a.evaluate(click('save'));
    await until(a, (x) => x.revision === 4);
    await b.evaluate(click('save'));
    s = await until(b, (x) => x.conflict);
    check(
        s.conflict && s.sms === 'Sekme B: {{first_name}}' && (await getCampaign(id)).revision.sms.text === 'Sekme A, ikinci: {{first_name}}',
        "B's save on revision 3 is refused: A's revision 4 stays, B keeps its text and sees the conflict",
    );
    check(s.blockers.includes('conflict') && s.approveDisabled, 'approval is blocked during the conflict');
    await b.evaluate(click('load-latest'));
    s = await until(b, (x) => !x.conflict);
    check(s.sms === 'Sekme A, ikinci: {{first_name}}' && !s.dirty && s.revision === 4, 'B loads the latest revision');

    // approve
    console.log('approve');
    await a.evaluate(`(() => { ${click('approve')}; ${click('approve')}; })()`); // double click
    s = await until(a, (x) => x.status === 'approved');
    const approvals = await a.evaluate(
        `performance.getEntriesByType('resource').filter((e) => e.name.endsWith('/api/campaigns/${id}/approval')).length`,
    );
    console.log(`    A: "${s.approved}"; approval requests sent: ${approvals}`);
    check(s.status === 'approved' && approvals === 1, 'a double click sends one approval and approves revision 4');
    check(s.smsDisabled === true && (await getCampaign(id)).approved_revision === 4, 'the approved texts can no longer be edited');
    await b.evaluate(click('approve'));
    s = await until(b, (x) => x.status === 'approved');
    console.log(`    B: "${s.notice}"`);
    check(s.notice.includes('zaten onaylandı'), 'a second approval from tab B is refused as already approved');

    // audience
    console.log('audience');
    addShopper(1, 'Birinci');
    const third = await createCampaign();
    const c = await chrome.newPage();
    try {
        await c.navigate(`${baseUrl}/campaigns/${third}`, '[data-testid=campaign-state]');
        s = await until(c, (x) => x.previewSms !== '');
        const reviewedCounts = s.counts;
        // Birinci buys and leaves the audience; İkinci, with the same channels, joins it. No count changes.
        purchase(1);
        addShopper(2, 'İkinci');
        await c.evaluate(click('approve'));
        s = await until(c, (x) => x.changes !== null && x.noticeKind === 'warning');
        console.log(`    counts reviewed ${reviewedCounts}, now ${s.counts}; panel: ${s.changedCounts}`);
        console.log(`    added: "${s.added}"; removed: "${s.removed}"`);
        check(
            s.counts === reviewedCounts && s.notice.includes('Kitle siz incelerken değişti') && (await getCampaign(third)).status === 'draft',
            'same counts, different people: the approval is refused',
        );
        check(
            s.added.includes('İkinci Denemeci') && s.removed.includes('Birinci Denemeci') && s.changed === '',
            'the screen shows who joined and who left',
        );
        check(s.approveDisabled && s.blockers.includes('audience_changed'), 'approval stays closed until the changes are reviewed');
        await c.evaluate(click('review-audience'));
        s = await until(c, (x) => x.changes === null);
        check(!s.approveDisabled && s.blockers.length === 0, 'after reviewing, approval opens again');

        // İkinci's name changes while the page is open; the next preview notices it, without trying to approve.
        sql(`update recipients set first_name = 'İkincisi' where external_ref = '${RUN}-2';`);
        const shown = Number(await c.evaluate(`${q('preview-recipient')}.value`));
        const other = (await getCampaign(third)).samples.find((member) => member.id !== shown);
        await c.evaluate(
            `(() => { const el = ${q('preview-recipient')}; el.value = '${other.id}'; el.dispatchEvent(new Event('change')); })()`,
        );
        s = await until(c, (x) => x.changes !== null && x.changed !== '');
        console.log(`    changed: "${s.changed}"`);
        check(
            s.changed.includes('Ad İkinci → İkincisi') && s.approveDisabled && s.blockers.includes('audience_changed'),
            'a changed name (a message value) shows up while editing and closes approval again',
        );
        await c.evaluate(click('review-audience'));
        await until(c, (x) => x.changes === null && !x.approveDisabled);
        await c.evaluate(click('approve'));
        s = await until(c, (x) => x.status === 'approved');
        console.log(`    "${s.approvedAudience}"`);
        const stored = JSON.parse(
            sql(`select a.members from campaigns c join campaign_audiences a on a.id = c.approved_audience_id where c.id = ${third};`),
        );
        const names = stored.map((member) => member.first_name);
        check(
            s.approvedAudience.includes('Onaylanan kitle') && names.includes('İkincisi') && !names.includes('Birinci') && !names.includes('İkinci'),
            `the reviewed audience is approved and stored person by person (${stored.length} people)`,
        );
    } finally {
        // Only this run's own recipients; the approved audience keeps its own copy of them.
        sql(`delete from recipients where external_ref like '${RUN}-%';`);
        c.close();
    }

    // cross-site
    console.log('cross-site');
    const target = await createCampaign();
    const targetVersion = (await getCampaign(target)).audience.version;
    const since = new Date().toISOString();
    const attack = `<!doctype html><title>attack</title>
<iframe name="sink"></iframe>
<form id="form" method="POST" action="${baseUrl}/api/campaigns/${target}/approval" target="sink"><input name="revision" value="1"><input name="audience_version" value="${targetVersion}"></form>
<script>
    document.getElementById('form').submit();
    const at = (path) => '${baseUrl}/api/campaigns/${target}/' + path;
    const approval = JSON.stringify({ revision: 1, audience_version: '${targetVersion}' });
    fetch(at('approval'), { method: 'POST', mode: 'no-cors', headers: { 'Content-Type': 'text/plain' }, body: approval });
    fetch(at('revisions'), { method: 'POST', mode: 'no-cors', headers: { 'Content-Type': 'text/plain' },
        body: JSON.stringify({ base_revision: 1, sms: { text: 'HACKED' }, email: { subject: 'x', body: 'y' } }) });
    fetch(at('approval'), { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: approval })
        .then(() => (document.title = 'json fetch went through'), () => (document.title = 'json fetch blocked'));
</script>`;
    const server = createServer((request, response) => {
        response.writeHead(200, { 'content-type': 'text/html' });
        response.end(attack);
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const port = server.address().port;
    const attacker = await chrome.newPage();
    for (const origin of [`http://localhost:${port}`, `http://127.0.0.1:${port}`]) {
        await attacker.navigate(`${origin}/attack`);
        const title = await waitUntil(() => attacker.evaluate(`document.title.startsWith('json') && document.title`), 5000);
        console.log(`    from ${origin}: ${title}`);
    }
    server.close();
    const after = await getCampaign(target);
    let arrived = 'n/a';
    try {
        // The server writes a request's log line shortly after answering it: look for a few seconds.
        const count = () =>
            execFileSync('docker', ['compose', 'logs', '--no-log-prefix', '--since', since, 'app'], { encoding: 'utf8' })
                .split('\n')
                .filter((line) => line.includes(`/api/campaigns/${target}/`)).length;
        arrived = (await waitUntil(() => count() >= 8 && count(), 5000)) || count();
    } catch {
        // Docker logs are only extra evidence; the campaign's state is the check.
    }
    console.log(`    requests from the attacker pages that reached the app: ${arrived}; campaign: ${after.status}, revision ${after.revision.number}`);
    check(
        after.status === 'draft' && after.revision.number === 1 && after.revision.sms.text !== 'HACKED',
        'pages on other origins could neither approve nor edit the campaign',
    );

    a.close();
    b.close();
    attacker.close();
} finally {
    await chrome.stop();
}

process.exitCode = exitCode();

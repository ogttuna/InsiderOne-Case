import { createServer } from 'node:http';
import type { AddressInfo } from 'node:net';
import { expect, test, type APIRequestContext, type Page } from '@playwright/test';
import { isolatedDatabase } from './isolated-database';

// Reviewing a saved campaign (PLAN Stage 7, DECISIONS.md §16) on the isolated stack of compose.e2e.yaml with the
// reference dataset: reload, edit, preview, an invalid draft, two tabs, a double click, an audience that changes
// after it was reviewed, and pages on other origins. Moved here from the browser check that ran on development data.

const BRIEF =
    "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması " +
    'gönder. Samimi ama kısa olsun.';
const BASE = 'http://localhost:8000';
const SAME_ORIGIN = { Origin: BASE, 'Sec-Fetch-Site': 'same-origin' };

interface Member {
    id: number;
    first_name: string;
    city: string;
}
interface Campaign {
    status: string;
    approved_revision: number | null;
    revision: { number: number; sms: { text: string } };
    audience: { version: string };
    samples: Member[];
}

/** A campaign generated from the example brief through the API (fake Claude), as revision 1. */
async function generate(request: APIRequestContext, abTest = false): Promise<number> {
    const response = await request.post('/api/generations', {
        data: { brief: BRIEF, ab_test: abTest },
        headers: SAME_ORIGIN,
    });
    // Blank lines only keep the stream alive while the model works (DECISIONS.md §20); they carry no event.
    const events = (await response.text())
        .split('\n')
        .filter((line) => line.trim() !== '')
        .map((line) => JSON.parse(line) as { type: string; campaign?: { id: number } });
    const done = events.at(-1);
    expect(done?.type).toBe('done');
    return Number(done?.campaign?.id);
}

async function campaign(request: APIRequestContext, id: number): Promise<Campaign> {
    return ((await (await request.get(`/api/campaigns/${id}`)).json()) as { data: Campaign }).data;
}

async function open(page: Page, id: number): Promise<void> {
    await page.goto(`/campaigns/${id}`);
    await expect(page.getByTestId('preview-sms')).not.toBeEmpty();
}

const blocker = (page: Page, name: string) => page.locator(`[data-blocker="${name}"]`);

test('a saved campaign survives a reload; edits stay unsaved until they are valid and saved', async ({
    page,
    request,
}) => {
    const id = await generate(request);
    const saved = await campaign(request, id);
    await open(page, id);
    await page.reload();
    const state = page.getByTestId('campaign-state');
    await expect(state).toHaveAttribute('data-status', 'draft');
    await expect(state).toHaveAttribute('data-revision', '1');
    await expect(page.getByTestId('edit-sms')).toHaveValue(saved.revision.sms.text);

    // Unsaved edits block approval; the preview fills the unsaved text in with the chosen person's values.
    const [first, second] = saved.samples;
    await page.getByTestId('edit-sms').fill('Merhaba {{first_name}}, {{city}} için %30 indirim seni bekliyor!');
    await expect(page.getByTestId('preview-sms')).toHaveText(
        `Merhaba ${first?.first_name}, ${first?.city} için %30 indirim seni bekliyor!`,
    );
    await expect(page.getByTestId('dirty-state')).toHaveAttribute('data-dirty', 'true');
    await expect(page.getByTestId('approve')).toBeDisabled();
    await expect(blocker(page, 'unsaved_changes')).toHaveCount(1);
    await page.getByTestId('preview-recipient').selectOption(String(second?.id));
    await expect(page.getByTestId('preview-sms')).toContainText(`Merhaba ${second?.first_name},`);

    // Over 160 once the values are filled in: flagged while typing, refused by the server, nothing saved.
    await page.getByTestId('edit-sms').fill(`{{first_name}} ${'ş'.repeat(158)}`);
    await expect(page.getByTestId('errors-sms')).toContainText('sınır 160');
    await page.getByTestId('save').click();
    await expect(page.getByTestId('notice')).toHaveAttribute('data-kind', 'error');
    expect((await campaign(request, id)).revision.number).toBe(1);

    // A valid edit becomes revision 2 and can be approved.
    await page.getByTestId('edit-sms').fill('Merhaba {{first_name}}, sepetindeki ürünlerde %30 indirim!');
    await expect(page.getByTestId('errors-sms')).toHaveCount(0);
    await page.getByTestId('save').click();
    await expect(state).toHaveAttribute('data-revision', '2');
    await expect(page.getByTestId('notice')).toContainText('Revizyon 2 kaydedildi');
    await expect(page.getByTestId('approve')).toBeEnabled();
});

test('two tabs: neither approves nor overwrites a revision the other replaced; a double click approves once', async ({
    page: a,
    context,
    request,
}) => {
    const id = await generate(request);
    const b = await context.newPage();
    await open(a, id);
    await open(b, id);

    // A saves revision 2; B still shows revision 1 and cannot approve it.
    await a.getByTestId('edit-sms').fill('Sekme A: {{first_name}}, indirim seni bekliyor.');
    await a.getByTestId('save').click();
    await expect(a.getByTestId('campaign-state')).toHaveAttribute('data-revision', '2');
    await b.getByTestId('approve').click();
    await b.getByTestId('approval-dialog-confirm').click();
    await expect(b.getByTestId('notice')).toHaveAttribute('data-kind', 'warning');
    await expect(b.getByTestId('campaign-state')).toHaveAttribute('data-revision', '2');
    await expect(b.getByTestId('edit-sms')).toHaveValue('Sekme A: {{first_name}}, indirim seni bekliyor.');
    expect((await campaign(request, id)).status).toBe('draft');

    // B edits revision 2 while A saves revision 3: B's save is refused, A's revision stays, B keeps its text.
    await b.getByTestId('edit-sms').fill('Sekme B: {{first_name}}');
    await a.getByTestId('edit-sms').fill('Sekme A, ikinci: {{first_name}}');
    await a.getByTestId('save').click();
    await expect(a.getByTestId('campaign-state')).toHaveAttribute('data-revision', '3');
    await b.getByTestId('save').click();
    await expect(b.getByTestId('conflict')).toBeVisible();
    await expect(b.getByTestId('edit-sms')).toHaveValue('Sekme B: {{first_name}}');
    expect((await campaign(request, id)).revision.sms.text).toBe('Sekme A, ikinci: {{first_name}}');
    await expect(blocker(b, 'conflict')).toHaveCount(1);
    await expect(b.getByTestId('approve')).toBeDisabled();
    await b.getByTestId('load-latest').click();
    await expect(b.getByTestId('conflict')).toHaveCount(0);
    await expect(b.getByTestId('edit-sms')).toHaveValue('Sekme A, ikinci: {{first_name}}');
    await expect(b.getByTestId('dirty-state')).toHaveAttribute('data-dirty', 'false');

    // A double click sends one approval and opens the dashboard; the texts can no longer be edited.
    let approvals = 0;
    a.on('request', (request) => {
        if (request.method() === 'POST' && request.url().endsWith(`/api/campaigns/${id}/approval`)) approvals++;
    });
    await a.getByTestId('approve').click();
    await a.getByTestId('approval-dialog-confirm').dblclick();
    await a.waitForURL(new RegExp(`/campaigns/${id}/delivery$`, 'u'));
    expect(approvals).toBe(1);
    expect((await campaign(request, id)).approved_revision).toBe(3);
    await a.goto(`/campaigns/${id}`);
    await expect(a.getByTestId('campaign-state')).toHaveAttribute('data-status', 'approved');
    await expect(a.getByTestId('edit-sms')).toBeDisabled();
    await expect(a.getByTestId('approved')).toBeVisible();

    // B, still showing the draft, is told it was already approved.
    await b.getByTestId('approve').click();
    await b.getByTestId('approval-dialog-confirm').click();
    await expect(b.getByTestId('campaign-state')).toHaveAttribute('data-status', 'approved');
    await expect(b.getByTestId('notice')).toContainText('zaten onaylandı');
});

test('a conflict while editing the English text of variant B is compared with the saved English B texts', async ({
    page: a,
    context,
    request,
}) => {
    const id = await generate(request, true);
    const turkishA = (await campaign(request, id)).revision.sms.text;
    const b = await context.newPage();
    for (const tab of [a, b]) {
        await open(tab, id);
        await tab.getByTestId('variant-tab-b').click();
        await tab.getByTestId('language-tab-en').click();
    }

    // A saves variant B's English SMS as revision 2 while B edits the same field on revision 1.
    await b.getByTestId('edit-sms').fill('Tab B: {{first_name}}, your basket is waiting.');
    await a.getByTestId('edit-sms').fill('Tab A: {{first_name}}, 30% off your basket.');
    await a.getByTestId('save').click();
    await expect(a.getByTestId('campaign-state')).toHaveAttribute('data-revision', '2');
    await b.getByTestId('save').click();

    // B compares its text with what is now saved where it is editing: variant B, English.
    const conflict = b.getByTestId('conflict');
    await expect(conflict).toBeVisible();
    await expect(conflict).toContainText('Tab A: {{first_name}}, 30% off your basket.');
    await expect(conflict).not.toContainText(turkishA);
    await expect(conflict).toContainText('B · İngilizce');
    await expect(b.getByTestId('edit-sms')).toHaveValue('Tab B: {{first_name}}, your basket is waiting.');
});

test('an audience that changed after it was reviewed is shown, must be reviewed, and is what gets approved', async ({
    page,
    request,
}) => {
    const db = await isolatedDatabase();
    const run = `e2e-${Date.now()}`;
    // An İstanbul shopper who added to cart two days before the reference date, with both channels: matches the
    // example rule.
    const addShopper = async (n: number, firstName: string): Promise<void> => {
        await db`
            with shopper as (
                insert into recipients (external_ref, first_name, last_name, email, phone, city, sms_consent, email_consent, created_at, updated_at)
                values (${`${run}-${n}`}, ${firstName}, 'Denemeci', ${`${run}-${n}@example.com`}, ${`+99900000999${n}`}, 'İstanbul', true, true, now(), now())
                returning id
            )
            insert into recipient_events (recipient_id, type, occurred_at)
            select shopper.id, 'cart_add', d.reference_date::timestamptz - interval '2 days' from shopper, demo_settings d where d.id = 1`;
    };
    try {
        await addShopper(1, 'Birinci');
        const id = await generate(request);
        await open(page, id);
        const counts = page.locator('[data-testid^=count-]');
        const reviewed = await counts.allTextContents();
        await page.getByTestId('approve').click();
        await expect(page.getByTestId('approval-summary')).toContainText('4 farklı kişiye');

        // Birinci buys and leaves the audience; İkinci, with the same channels, joins it. No count changes.
        await db`insert into recipient_events (recipient_id, type, occurred_at)
            select r.id, 'purchase', d.reference_date::timestamptz - interval '1 day'
            from recipients r, demo_settings d where r.external_ref = ${`${run}-1`} and d.id = 1`;
        await addShopper(2, 'İkinci');
        await page.getByTestId('approval-dialog-confirm').click();
        await expect(page.getByTestId('notice')).toContainText('Kitle siz incelerken değişti');
        await expect(page.getByTestId('audience-added')).toContainText('İkinci Denemeci');
        await expect(page.getByTestId('audience-removed')).toContainText('Birinci Denemeci');
        await expect(page.getByTestId('audience-changed')).toHaveCount(0);
        expect(await counts.allTextContents()).toEqual(reviewed);
        expect((await campaign(request, id)).status).toBe('draft');
        await expect(page.getByTestId('approve')).toBeDisabled();
        await expect(blocker(page, 'audience_changed')).toHaveCount(1);
        await page.getByTestId('review-audience').click();
        await expect(page.getByTestId('audience-changes')).toHaveCount(0);
        await expect(page.getByTestId('approve')).toBeEnabled();

        // İkinci's name changes while the page is open: the next preview notices it, and approval closes again.
        await db`update recipients set first_name = 'İkincisi' where external_ref = ${`${run}-2`}`;
        const shown = Number(await page.getByTestId('preview-recipient').inputValue());
        const other = (await campaign(request, id)).samples.find((member) => member.id !== shown);
        await page.getByTestId('preview-recipient').selectOption(String(other?.id));
        await expect(page.getByTestId('audience-changed')).toContainText('Ad İkinci → İkincisi');
        await expect(page.getByTestId('approve')).toBeDisabled();
        await page.getByTestId('review-audience').click();
        await expect(page.getByTestId('approve')).toBeEnabled();
        await page.getByTestId('approve').click();
        await page.getByTestId('approval-dialog-confirm').click();
        await page.waitForURL(new RegExp(`/campaigns/${id}/delivery$`, 'u'));

        // The reviewed audience was approved and stored person by person.
        await page.goto(`/campaigns/${id}`);
        await expect(page.getByTestId('approved-audience')).toContainText('Onaylanan kitle');
        const [stored] = await db<{ members: { first_name: string }[] }[]>`
            select a.members from campaigns c join campaign_audiences a on a.id = c.approved_audience_id where c.id = ${id}`;
        const names = (stored?.members ?? []).map((member) => member.first_name);
        expect(names).toContain('İkincisi');
        expect(names).not.toContain('Birinci');
        expect(names).not.toContain('İkinci');
    } finally {
        // Only this test's own recipients: other tests expect the reference dataset. The approved audience keeps its
        // own copy of them.
        await db`delete from recipients where external_ref like ${`${run}-%`}`;
        await db.end();
    }
});

test('pages on other origins can neither approve nor edit a campaign', async ({ page, request }) => {
    const id = await generate(request);
    const version = (await campaign(request, id)).audience.version;
    const api = `${BASE}/api/campaigns/${id}/`;
    const approval = JSON.stringify({ revision: 1, audience_version: version });
    const attack = `<!doctype html><title>attack</title>
<iframe name="sink"></iframe>
<form id="form" method="POST" action="${api}approval" target="sink"><input name="revision" value="1"><input name="audience_version" value="${version}"></form>
<script>
    document.getElementById('form').submit();
    fetch('${api}approval', { method: 'POST', mode: 'no-cors', headers: { 'Content-Type': 'text/plain' }, body: '${approval}' });
    fetch('${api}revisions', { method: 'POST', mode: 'no-cors', headers: { 'Content-Type': 'text/plain' },
        body: JSON.stringify({ base_revision: 1, sms: { text: 'HACKED' }, email: { subject: 'x', body: 'y' } }) });
    fetch('${api}approval', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '${approval}' })
        .then(() => (document.title = 'json fetch went through'), () => (document.title = 'json fetch blocked'));
</script>`;
    // A real server on this machine serves the attacking page, so the browser lets its requests reach the app (a
    // page it considers public may not call a local address at all). Another port on localhost is the same site,
    // 127.0.0.1 another one.
    const server = createServer((_, response) => response.writeHead(200, { 'Content-Type': 'text/html' }).end(attack));
    await new Promise<void>((resolve) => server.listen(0, '127.0.0.1', resolve));
    const port = (server.address() as AddressInfo).port;
    const answers: number[] = [];
    page.on('response', (response) => {
        if (response.request().method() === 'POST' && response.url().startsWith(api)) answers.push(response.status());
    });
    try {
        for (const origin of [`http://localhost:${port}`, `http://127.0.0.1:${port}`]) {
            await page.goto(`${origin}/attack`);
            await expect(page).toHaveTitle('json fetch blocked');
            // Each page's form and its two no-cors requests reach the app; the JSON one is stopped by the browser.
            await expect.poll(() => answers.length).toBeGreaterThanOrEqual(origin.includes('localhost') ? 3 : 6);
        }
    } finally {
        server.close();
    }

    // The app refused every request that reached it; the campaign is unchanged.
    expect(answers).toHaveLength(6);
    expect(answers.every((status) => status === 403)).toBe(true);
    const after = await campaign(request, id);
    expect([after.status, after.revision.number, after.revision.sms.text === 'HACKED']).toEqual(['draft', 1, false]);
});

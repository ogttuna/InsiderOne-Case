import { expect, test, type APIRequestContext, type Page } from '@playwright/test';
import { isolatedDatabase } from './isolated-database';

// Leaving the generation screen for another campaign while a generation runs (DECISIONS.md §15), on the isolated
// stack with the fake Claude service. The request is aborted and the server stops at its next writes to the closed
// connection: the call to Claude never completes and nothing is saved. The page that was opened stays as it is, and
// the generation screen starts fresh when the user comes back.
//
// Here the browser shares the app's localhost, so the server notices at once. Through Docker's port proxy (a browser
// on the host) it takes about a second: leaving while the audience is prepared, the content call then starts and is
// cut within its first pieces (measured in Stage 9, docs/PLAN.md). The tests check what holds in both cases.

const BRIEF =
    "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması " +
    'gönder. Samimi ama kısa olsun.';
const SAME_ORIGIN = { Origin: 'http://localhost:8000', 'Sec-Fetch-Site': 'same-origin' };
const FAKE_CLAUDE = process.env.E2E_FAKE_CLAUDE_URL ?? 'http://fake-anthropic:8080';

interface Call {
    id: string;
    task: 'audience' | 'drafts';
    state: string;
    sent?: number;
    total?: number | null;
}

/** A campaign generated from the example brief through the API (fake Claude): the page the user goes to. */
async function generate(request: APIRequestContext): Promise<number> {
    const response = await request.post('/api/generations', { data: { brief: BRIEF }, headers: SAME_ORIGIN });
    const events = (await response.text())
        .split('\n')
        .filter((line) => line.trim() !== '')
        .map((line) => JSON.parse(line) as { type: string; campaign?: { id: number } });
    expect(events.at(-1)?.type).toBe('done');
    return Number(events.at(-1)?.campaign?.id);
}

/** The fake service's calls made after `known` was taken. */
async function callsSince(request: APIRequestContext, known: Set<string>): Promise<Call[]> {
    const calls = (await (await request.get(`${FAKE_CLAUDE}/calls`)).json()) as Call[];
    return calls.filter((call) => !known.has(call.id));
}

async function knownCalls(request: APIRequestContext): Promise<Set<string>> {
    return new Set((await callsSince(request, new Set())).map((call) => call.id));
}

/** How many campaigns exist, and the newest one: read from the isolated stack's own database. */
async function savedCampaigns(): Promise<{ count: number; newest: number | null }> {
    const sql = await isolatedDatabase();
    try {
        const [row] = await sql<{ count: string; newest: number | null }[]>`
            select count(*) as count, max(id) as newest from campaigns`;
        return { count: Number(row?.count), newest: row?.newest ?? null };
    } finally {
        await sql.end();
    }
}

async function startGeneration(page: Page, brief: string): Promise<void> {
    await page.goto('/');
    await page.getByTestId('brief').fill(brief);
    await page.getByTestId('generate').click();
}

/** Opens the other campaign from the list on the generation screen, as a user would. */
async function leaveFor(page: Page, id: number): Promise<void> {
    await page
        .getByTestId('recent-campaigns')
        .getByRole('link', { name: new RegExp(`^#${id} `, 'u') })
        .click();
    await expect(page).toHaveURL(`/campaigns/${id}`);
    await expect(page.getByRole('heading', { name: `Kampanya #${id}` })).toBeVisible();
}

/** The page that was opened is still the same; back on the generation screen, nothing of the old run is left. */
async function untouched(page: Page, id: number): Promise<void> {
    await expect(page).toHaveURL(`/campaigns/${id}`);
    await expect(page.getByRole('heading', { name: `Kampanya #${id}` })).toBeVisible();

    await page.goBack();
    await expect(page.getByTestId('brief')).toHaveValue('');
    await expect(page.getByTestId('generation-status')).toHaveText('');
    await expect(page.getByTestId('audience')).toHaveCount(0);
    await expect(page.getByTestId('draft')).toHaveCount(0);
    await expect(page.getByTestId('recent-campaigns').getByRole('link').first()).toHaveAccessibleName(
        new RegExp(`^#${id} `, 'u'),
    );
}

test('leaving while the audience is being prepared stops the generation; nothing is saved', async ({
    page,
    request,
}) => {
    const other = await generate(request);
    const before = await savedCampaigns();
    const known = await knownCalls(request);

    // The fake answers the audience call after 3 s; the user opens another campaign meanwhile.
    await startGeneration(page, `${BRIEF} #slow-audience`);
    await expect(page.getByTestId('generation-status')).toHaveText('Kitle belirleniyor…');
    await leaveFor(page, other);

    // The audience answer reaches the server, which then stops: no content call is made, or it is cut before its end.
    await expect
        .poll(async () => (await callsSince(request, known)).find((call) => call.task === 'audience')?.state, {
            timeout: 10_000,
        })
        .toBe('answered');
    // Had it gone on, the drafts would have streamed for about 4 s more and then been saved.
    await page.waitForTimeout(6_000);
    const drafts = (await callsSince(request, known)).find((call) => call.task === 'drafts');
    if (drafts !== undefined) {
        expect(drafts.state).toBe('closed');
        expect(drafts.sent).toBeLessThan(Number(drafts.total));
    }

    expect(await savedCampaigns()).toEqual(before);
    await untouched(page, other);
});

test('leaving while the drafts stream cuts the stream before its end; nothing is saved', async ({ page, request }) => {
    const other = await generate(request);
    const before = await savedCampaigns();
    const known = await knownCalls(request);

    await startGeneration(page, BRIEF);
    await expect(page.getByTestId('sms-text')).not.toBeEmpty();
    await expect(page.getByTestId('generation-status')).toHaveText('İçerik yazılıyor…');
    await leaveFor(page, other);

    // The server stops at its next write to the closed connection, which also closes its call to Claude.
    await expect
        .poll(async () => (await callsSince(request, known)).find((call) => call.task === 'drafts')?.state, {
            timeout: 15_000,
        })
        .toBe('closed');
    const drafts = (await callsSince(request, known)).find((call) => call.task === 'drafts');
    expect(drafts?.sent).toBeLessThan(Number(drafts?.total));

    // Had it gone on, the rest of the stream would have taken a few seconds more and then been saved.
    await page.waitForTimeout(2_000);
    expect(await savedCampaigns()).toEqual(before);
    await untouched(page, other);
});

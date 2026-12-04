import { expect, test, type APIRequestContext, type Page } from '@playwright/test';
import { isolatedDatabase } from './isolated-database';

// The campaigns screen with more campaigns than one page holds (20), on the isolated stack of compose.e2e.yaml: every
// campaign is reachable page by page, the filters show counts over every campaign, and the page and filter survive a
// reload and the back button. Other tests share this database, so the expectations come from the API's own counts.
//
// The list is under test here, not generation: one campaign is generated through the API and the rest are copies of
// it written straight into the isolated database. Streaming a generation for each of 20 or more campaigns took longer
// than a test may run on a fresh stack.

const BRIEF =
    "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması " +
    'gönder. Samimi ama kısa olsun.';
const BASE = 'http://localhost:8000';
const SAME_ORIGIN = { Origin: BASE, 'Sec-Fetch-Site': 'same-origin' };

interface Meta {
    page: number;
    pages: number;
    total: number;
    counts: { all: number; draft: number; approved: number };
}
interface Summary {
    id: number;
    status: 'draft' | 'approved';
}

async function list(request: APIRequestContext, query = ''): Promise<{ data: Summary[]; meta: Meta }> {
    const response = await request.get(`/api/campaigns${query}`);
    expect(response.ok()).toBe(true);
    return (await response.json()) as { data: Summary[]; meta: Meta };
}

/** A campaign generated from the example brief through the API (fake Claude), as revision 1. */
async function generate(request: APIRequestContext): Promise<number> {
    const response = await request.post('/api/generations', { data: { brief: BRIEF }, headers: SAME_ORIGIN });
    const events = (await response.text())
        .split('\n')
        .filter((line) => line.trim() !== '')
        .map((line) => JSON.parse(line) as { type: string; campaign?: { id: number } });
    expect(events.at(-1)?.type).toBe('done');
    return Number(events.at(-1)?.campaign?.id);
}

/**
 * Copies of a campaign, as new campaigns: its row and its revisions, every column but the ids, so each copy is the
 * same draft the app saved. Returns the copies' ids, oldest first.
 */
async function copies(source: number, count: number): Promise<number[]> {
    const db = await isolatedDatabase();
    try {
        // The column names, quoted: they come from the database itself, and postgres.js reads an array placed in an
        // insert as rows to insert, not as names.
        const columns = async (table: string): Promise<string> =>
            (
                await db<{ name: string }[]>`
                    select column_name as name from information_schema.columns
                    where table_schema = current_schema() and table_name = ${table} and column_name not in ('id', 'campaign_id')
                    order by ordinal_position`
            )
                .map((column) => `"${column.name.replaceAll('"', '""')}"`)
                .join(', ');
        const [campaign, revision] = [await columns('campaigns'), await columns('campaign_revisions')];
        // Data-modifying CTEs run once and to completion, so every copy gets its revisions in the same statement.
        const rows = await db.unsafe<{ id: number }[]>(
            `with copy as (
                insert into campaigns (${campaign})
                select ${campaign} from campaigns, generate_series(1, $1::int) where campaigns.id = $2
                returning id
            ), revisions as (
                insert into campaign_revisions (campaign_id, ${revision})
                select copy.id, ${revision} from copy, campaign_revisions where campaign_revisions.campaign_id = $2
            )
            select id from copy order by id`,
            [count, source],
        );
        expect(rows).toHaveLength(count);
        return rows.map((row) => Number(row.id));
    } finally {
        await db.end();
    }
}

async function approve(request: APIRequestContext, id: number): Promise<void> {
    const campaign = (await (await request.get(`/api/campaigns/${id}`)).json()) as {
        data: { audience: { version: string } };
    };
    const response = await request.post(`/api/campaigns/${id}/approval`, {
        data: { revision: 1, audience_version: campaign.data.audience.version },
        headers: SAME_ORIGIN,
    });
    expect(response.status()).toBe(200);
}

/** The campaign ids the list on screen shows, top to bottom, once the given page of the list is on screen. */
async function shownIds(page: Page, number?: number): Promise<number[]> {
    if (number !== undefined) {
        await expect(page.getByTestId('pager')).toHaveAttribute('data-page', String(number));
    }
    const rows = page.getByTestId('campaign-list').locator('li[data-campaign-id]');
    return (await rows.evaluateAll((items) => items.map((item) => item.getAttribute('data-campaign-id')))).map(Number);
}

test('more campaigns than a page holds are all reachable page by page, with counts over every campaign', async ({
    page,
    request,
}) => {
    // At least 23 campaigns, some approved: more than one page whatever other tests left behind. One generated, the
    // rest copies of it; one of each kind is approved through the API.
    const before = (await list(request)).meta.counts.all;
    const missing = Math.max(3, 23 - before);
    const generated = await generate(request);
    const created = [generated, ...(await copies(generated, missing - 1))];
    await approve(request, created[0] ?? 0);
    await approve(request, created[1] ?? 0);
    const { meta } = await list(request);
    expect(meta.counts.all).toBeGreaterThan(20);
    expect(meta.counts.approved).toBeGreaterThanOrEqual(2);

    // Every campaign the API knows, newest first, page by page.
    const all: number[] = [];
    for (let p = 1; p <= meta.pages; p++) {
        all.push(...(await list(request, `?page=${p}`)).data.map((item) => item.id));
    }
    expect(all).toHaveLength(meta.counts.all);

    // The first page: 20 campaigns, the filters' counts over every campaign, a way to the next page.
    await page.goto('/campaigns');
    await expect(page.getByTestId('pager')).toHaveAttribute('data-pages', String(meta.pages));
    expect(await shownIds(page, 1)).toEqual(all.slice(0, 20));
    for (const key of ['all', 'draft', 'approved'] as const) {
        await expect(page.getByTestId(`filter-${key}`)).toHaveAttribute('data-count', String(meta.counts[key]));
    }
    await expect(page.getByTestId('list-range')).toHaveText(`1–20 / ${meta.counts.all} kampanya`);
    await expect(page.getByTestId('page-prev')).toHaveCount(0);

    // Page by page to the last one, which holds the oldest campaign; together the pages show each campaign once.
    const seen: number[] = [...(await shownIds(page, 1))];
    for (let p = 2; p <= meta.pages; p++) {
        await page.getByTestId('page-next').click();
        await expect(page).toHaveURL(`/campaigns?page=${p}`);
        seen.push(...(await shownIds(page, p)));
    }
    expect(seen).toEqual(all);
    await expect(page.getByTestId('page-next')).toHaveCount(0);
    const last = all.slice((meta.pages - 1) * 20);
    await expect(page.getByTestId('list-range')).toHaveText(
        `${(meta.pages - 1) * 20 + 1}–${meta.counts.all} / ${meta.counts.all} kampanya`,
    );

    // A reload stays on the page; an old campaign there opens.
    await page.reload();
    expect(await shownIds(page, meta.pages)).toEqual(last);
    await page.locator(`li[data-campaign-id="${last.at(-1)}"] a`).click();
    await expect(page).toHaveURL(`/campaigns/${last.at(-1)}`);
    await page.goBack();
    expect(await shownIds(page, meta.pages)).toEqual(last);

    // A filter starts at its first page, lists only its campaigns and keeps every count; back returns to the page.
    await page.getByTestId('filter-approved').click();
    await expect(page).toHaveURL('/campaigns?status=approved');
    await expect(page.getByTestId('filter-approved')).toHaveAttribute('aria-current', 'page');
    const approved = (await list(request, '?status=approved')).data.map((item) => item.id);
    expect(await shownIds(page, 1)).toEqual(approved.slice(0, 20));
    await expect(page.getByTestId('filter-all')).toHaveAttribute('data-count', String(meta.counts.all));
    await page.getByTestId('filter-draft').click();
    await expect(page.getByTestId('list-range')).toContainText(`/ ${meta.counts.draft} kampanya`);
    await page.goBack();
    await page.goBack();
    await expect(page).toHaveURL(`/campaigns?page=${meta.pages}`);
    expect(await shownIds(page, meta.pages)).toEqual(last);

    // Past the last page: nothing listed, and a way to the last page.
    await page.goto(`/campaigns?page=${meta.pages + 1}`);
    await expect(page.getByTestId('past-last-page')).toBeVisible();
    await page.getByRole('link', { name: 'Son sayfaya git' }).click();
    expect(await shownIds(page, meta.pages)).toEqual(last);
});

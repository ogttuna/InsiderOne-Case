import { expect, test, type APIRequestContext } from '@playwright/test';
import { isolatedDatabase } from './isolated-database';

const BRIEF =
    "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması " +
    'gönder. Samimi ama kısa olsun.';
const FAKE = process.env.E2E_FAKE_CLAUDE_URL ?? 'http://fake-anthropic:8080';

interface Call {
    id: string;
    task: string;
    repair: number;
    state: string;
}

async function calls(request: APIRequestContext): Promise<Call[]> {
    return (await (await request.get(`${FAKE}/calls`)).json()) as Call[];
}

async function campaignCount(): Promise<number> {
    const sql = await isolatedDatabase();
    try {
        const [row] = await sql<{ count: number }[]>`select count(*)::int as count from campaigns`;
        return Number(row?.count);
    } finally {
        await sql.end();
    }
}

test('two shared corrections replace invalid A/B texts in both languages and save only the final draft', async ({
    page,
    request,
}, testInfo) => {
    const before = await campaignCount();
    const known = new Set((await calls(request)).map((call) => call.id));
    await page.goto('/');
    await expect(page.getByTestId('claude-mode')).toHaveAttribute('data-mode', 'fake');
    await page.getByTestId('brief').fill(`${BRIEF} #repair-rule #repair-draft`);
    await page.getByTestId('ab-test').check();
    await page.getByTestId('generate').click();

    await expect(page.getByTestId('generation-status')).toHaveText('Kitle kuralı düzeltiliyor (1/2)…');
    await expect(page.getByTestId('sms-text')).toContainText('Geçersiz taslak SMS');
    expect(await campaignCount()).toBe(before);
    await page.screenshot({ path: testInfo.outputPath('before-correction.png'), fullPage: true });

    // The entire first A/B answer must arrive before validation can trigger its correction.
    await expect(page.getByTestId('generation-status')).toHaveText('İçerik düzeltiliyor (2/2)…', { timeout: 30_000 });
    await expect(page.getByTestId('draft')).not.toContainText('Geçersiz taslak');
    await expect(page.getByTestId('count-SMS')).toHaveText('2');
    await page.screenshot({ path: testInfo.outputPath('correcting.png'), fullPage: true });
    await page.waitForURL(/\/campaigns\/\d+$/u);

    for (const variant of ['a', 'b']) {
        await page.getByTestId(`variant-tab-${variant}`).click();
        for (const language of ['tr', 'en']) {
            await page.getByTestId(`language-tab-${language}`).click();
            for (const field of ['sms', 'subject', 'body']) {
                const value = await page.getByTestId(`edit-${field}`).inputValue();
                expect(value).not.toBe('');
                expect(value).not.toContain('Geçersiz taslak');
            }
        }
    }
    expect(await campaignCount()).toBe(before + 1);
    expect(
        (await calls(request)).filter((call) => !known.has(call.id)).map(({ task, repair }) => ({ task, repair })),
    ).toEqual([
        { task: 'audience', repair: 0 },
        { task: 'audience', repair: 1 },
        { task: 'drafts', repair: 0 },
        { task: 'drafts', repair: 2 },
    ]);
    await page.screenshot({ path: testInfo.outputPath('corrected-campaign.png'), fullPage: true });
});

test('a persistently invalid answer stops after two corrections, clears the invalid texts and saves nothing', async ({
    page,
    request,
}, testInfo) => {
    const before = await campaignCount();
    const known = new Set((await calls(request)).map((call) => call.id));
    await page.goto('/');
    await page.getByTestId('brief').fill(`${BRIEF} #invalid-draft`);
    await page.getByTestId('generate').click();
    await expect(page.getByTestId('generation-error')).toHaveAttribute('data-code', 'invalid_output', {
        timeout: 45_000,
    });
    await expect(page.getByTestId('generation-error')).toContainText('2 otomatik düzeltmeden sonra');
    for (const language of ['tr', 'en']) {
        await page.getByTestId(`draft-language-${language}`).click();
        const suffix = language === 'en' ? '-en' : '';
        for (const field of ['sms-text', 'email-subject', 'email-body']) {
            await expect(page.getByTestId(`${field}${suffix}`)).toBeEmpty();
        }
    }
    await expect(page.getByTestId('generate')).toBeEnabled();
    expect(await campaignCount()).toBe(before);
    const made = (await calls(request)).filter((call) => !known.has(call.id));
    expect(made.map((call) => call.repair)).toEqual([0, 0, 1, 2]);
    expect(made.every((call) => ['answered', 'completed'].includes(call.state))).toBe(true);
    await page.screenshot({ path: testInfo.outputPath('corrections-exhausted.png'), fullPage: true });
});

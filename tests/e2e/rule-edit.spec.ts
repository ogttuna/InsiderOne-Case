import { expect, test, type APIRequestContext, type Page } from '@playwright/test';
import type { Campaign } from '../../resources/js/types/campaign';

const BRIEF =
    "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması gönder. Samimi ama kısa olsun.";
const HEADERS = { Origin: 'http://localhost:8000', 'Sec-Fetch-Site': 'same-origin' };
const PROVIDER = process.env.E2E_PROVIDER_URL ?? 'http://mock-provider:8090';

async function generate(request: APIRequestContext, page: Page, abTest = false): Promise<number> {
    const answer = await request.post('/api/generations', {
        data: { brief: BRIEF, ab_test: abTest },
        headers: HEADERS,
    });
    const events = (await answer.text())
        .split('\n')
        .filter((line) => line.trim() !== '')
        .map((line) => JSON.parse(line) as { type: string; campaign?: { id: number } });
    expect(events.at(-1)?.type).toBe('done');
    const id = Number(events.at(-1)?.campaign?.id);
    await page.goto(`/campaigns/${id}`);
    await expect(page.getByTestId('preview-sms')).not.toBeEmpty();
    return id;
}

async function saved(request: APIRequestContext, id: number): Promise<Campaign> {
    return ((await (await request.get(`/api/campaigns/${id}`)).json()) as { data: Campaign }).data;
}

test('editing a rule previews its new people, saves a revision and sends only after the reviewed dialog is confirmed', async ({
    page,
    request,
}, info) => {
    const id = await generate(request, page);
    let approvals = 0;
    page.on('request', (req) => {
        if (req.method() === 'POST' && req.url().endsWith(`/api/campaigns/${id}/approval`)) approvals++;
    });
    await page.getByTestId('rule-city-0').selectOption('Ankara');
    await expect(page.getByTestId('count-Ulaşılabilir')).toHaveText('1');
    await expect(page.getByTestId('preview-sms')).toContainText('Elif');
    await expect(page.getByTestId('approve')).toBeDisabled();
    expect((await saved(request, id)).revision.rule.conditions[0]).toEqual({ type: 'city', equals: 'İstanbul' });
    await page.getByTestId('save').click();
    await expect(page.getByTestId('campaign-state')).toHaveAttribute('data-revision', '2');
    await expect(page.getByTestId('audience-changes')).toBeVisible();
    await page.getByTestId('review-audience').click();
    await info.attach('edited-rule-desktop', {
        body: await page.screenshot({ fullPage: true, path: info.outputPath('edited-rule-desktop.png') }),
        contentType: 'image/png',
    });

    await page.getByTestId('approve').click();
    const dialog = page.getByTestId('approval-dialog');
    await expect(dialog).toBeVisible();
    await expect(dialog).toContainText('Revizyon 2');
    await expect(dialog).toContainText('Ankara');
    await expect(page.getByTestId('approval-summary')).toHaveText('1 farklı kişiye, 1 SMS ve 1 e-posta gönderilecek.');
    await expect(page.getByTestId('approval-dialog-cancel')).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(page.getByTestId('approval-dialog-confirm')).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(page.getByTestId('approval-dialog-cancel')).toBeFocused();
    await page.keyboard.press('Shift+Tab');
    await expect(page.getByTestId('approval-dialog-confirm')).toBeFocused();
    expect(approvals).toBe(0);
    expect((await saved(request, id)).status).toBe('draft');
    await page.keyboard.press('Escape');
    await expect(dialog).not.toBeVisible();
    await expect(page.getByTestId('approve')).toBeFocused();
    expect(approvals).toBe(0);

    await page.setViewportSize({ width: 390, height: 844 });
    await page.getByTestId('approve').click();
    await expect(dialog).toBeVisible();
    const bounds = await dialog.boundingBox();
    expect(bounds?.width).toBeLessThanOrEqual(390);
    await info.attach('approval-mobile', {
        body: await page.screenshot({ path: info.outputPath('approval-mobile.png') }),
        contentType: 'image/png',
    });
    await page.getByTestId('approval-dialog-confirm').click();
    await page.waitForURL(`/campaigns/${id}/delivery`);
    await expect(page.getByTestId('delivery-state')).toHaveAttribute('data-state', 'done', { timeout: 30_000 });
    expect(approvals).toBe(1);
    const messages = (
        (await (await request.get(`${PROVIDER}/v1/messages?campaign_id=${id}`)).json()) as {
            data: { to: string; body: string }[];
        }
    ).data;
    expect(messages.map((m) => m.to).sort()).toEqual(['+9990000000005', 'k5@example.com']);
    expect(messages.every((m) => m.body.includes('Elif'))).toBe(true);
    await page.goto(`/campaigns/${id}`);
    await expect(page.getByTestId('rule-editor')).toHaveCount(0);
    await expect(page.getByTestId('preview-sms')).toContainText('Elif');
});

test('invalid and empty rules never show the old audience; a rule-only edit also asks before leaving', async ({
    page,
    request,
}, info) => {
    const id = await generate(request, page, true);
    const split = page.locator('p').filter({ hasText: 'A/B: onaylanınca kitle kişi bazında bölünür' });
    await page.getByTestId('rule-city-0').selectOption('Ankara');
    await expect(page.getByTestId('count-Ulaşılabilir')).toHaveText('1');
    await expect(split).toContainText('varyant A 1, varyant B 0 kişiye gider');
    await page.getByTestId('rule-days-1').fill('0');
    const ruleError = page.getByTestId('rule-condition-1').getByRole('alert');
    await expect(ruleError).toHaveText('Gün sayısı en az 1 olmalı.');
    await expect(page.getByTestId('count-SMS')).toHaveCount(0);
    await expect(page.getByTestId('preview-sms')).toHaveCount(0);
    await expect(split).toHaveCount(0);
    await page.getByTestId('rule-days-1').fill('366');
    await expect(ruleError).toHaveText('Gün sayısı en fazla 365 olabilir.');
    await expect(page.getByTestId('approve')).toBeDisabled();
    await page.screenshot({ path: info.outputPath('readable-rule-error.png'), fullPage: true });
    await page.getByTestId('rule-days-1').fill('0');
    await expect(ruleError).toHaveText('Gün sayısı en az 1 olmalı.');
    await page.getByTestId('save').click();
    await expect(page.getByTestId('notice')).toHaveAttribute('data-kind', 'error');
    expect((await saved(request, id)).revision.number).toBe(1);
    await page.getByTestId('nav-system').click();
    await expect(page.getByTestId('leave-dialog')).toBeVisible();
    await page.getByTestId('leave-dialog-cancel').click();
    await expect(page.getByTestId('rule-days-1')).toHaveValue('0');
    for (let i = 0; i < 3; i++) await page.getByRole('button', { name: 'Koşul 1 kaldır', exact: true }).click();
    await expect(page.getByTestId('rule-editor')).toContainText('Boş kural herkesi seçmez');
    await expect(page.getByTestId('count-Ulaşılabilir')).toHaveCount(0);
    await expect(split).toHaveCount(0);
    await page.getByTestId('save').click();
    await expect(page.getByTestId('notice')).toHaveAttribute('data-kind', 'error');
    expect((await saved(request, id)).revision.number).toBe(1);
    await expect(page.getByTestId('approve')).toBeDisabled();
    await page.getByTestId('nav-system').click();
    await page.getByTestId('leave-dialog-confirm').click();
    await expect(page).toHaveURL('/system');
});

test('a dialog never silently switches to a newer rule even when its audience is identical', async ({
    page,
    request,
}) => {
    const id = await generate(request, page);
    await page.getByTestId('approve').click();
    const current = await saved(request, id);
    const rule = structuredClone(current.revision.rule);
    const cart = rule.conditions.find((condition) => condition.type === 'activity' && condition.event === 'cart_add');
    if (cart?.type !== 'activity') throw new Error('Expected cart rule');
    cart.within_days = 29;
    const edit = await request.post(`/api/campaigns/${id}/revisions`, {
        headers: HEADERS,
        data: {
            base_revision: 1,
            rule,
            sms: current.revision.sms,
            email: current.revision.email,
            en: current.revision.en,
        },
    });
    expect(edit.status()).toBe(201);
    expect((await saved(request, id)).audience.version).toBe(current.audience.version);
    await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
    await expect(page.getByTestId('campaign-state')).toHaveAttribute('data-revision', '2');
    await expect(page.getByTestId('approval-dialog')).toContainText('Revizyon 1');
    await expect(page.getByTestId('approval-dialog')).toContainText('Kural, revizyon veya kitle değişti');
    await expect(page.getByTestId('approval-dialog-confirm')).toBeDisabled();
    expect((await saved(request, id)).status).toBe('draft');
    await page.getByTestId('approval-dialog-cancel').click();
    await page.getByTestId('approve').click();
    await expect(page.getByTestId('approval-dialog')).toContainText('Revizyon 2');
    await expect(page.getByTestId('approval-dialog-confirm')).toBeEnabled();
    await page.getByTestId('approval-dialog-cancel').click();
});

test('an old candidate preview arriving late cannot replace the newer rule audience', async ({ page, request }) => {
    const id = await generate(request, page);
    let held = false;
    let released = false;
    let release: () => void = () => {};
    const gate = new Promise<void>((resolve) => {
        release = resolve;
    });
    await page.route(`**/api/campaigns/${id}/preview`, async (route) => {
        const data = route.request().postDataJSON() as { rule: { conditions: { equals?: string }[] } };
        if (held || data.rule.conditions[0]?.equals !== 'Ankara') return route.continue();
        const answer = await route.fetch();
        held = true;
        await gate;
        try {
            await route.fulfill({ response: answer });
        } finally {
            released = true;
        }
    });
    try {
        await page.getByTestId('rule-city-0').selectOption('Ankara');
        await expect.poll(() => held).toBe(true);
        await page.getByTestId('rule-city-0').selectOption('İstanbul');
        await expect(page.getByTestId('preview-sms')).toContainText('Ayşe');
        release();
        await expect.poll(() => released).toBe(true);
        await expect(page.getByTestId('count-Eşleşen')).toHaveText('4');
        await expect(page.getByTestId('preview-sms')).toContainText('Ayşe');
        await expect(page.getByTestId('dirty-state')).toHaveAttribute('data-dirty', 'false');
    } finally {
        release();
    }
});

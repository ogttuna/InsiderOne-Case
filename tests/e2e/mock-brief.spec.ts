import { expect, test } from '@playwright/test';
import { isolatedDatabase } from './isolated-database';

const FAKE = process.env.E2E_FAKE_CLAUDE_URL ?? 'http://fake-anthropic:8080';
const PROVIDER = process.env.E2E_PROVIDER_URL ?? 'http://mock-provider:8090';
const BRIEF =
    'Lütfen Ankara’daki son 15 günde sepetine ürün ekleyip satın almamış müşterilere %17 indirim ve SEPET17 kodunu hatırlat. Samimi ve kısa olsun.';

interface Texts {
    sms: { text: string };
    email: { subject: string; body: string };
}

test('a new mock brief changes the rule, counts and all four drafts; approval delivers the requested offer', async ({
    page,
    request,
}, testInfo) => {
    await page.goto('/');
    await expect(page.getByTestId('claude-mode')).toHaveAttribute('data-mode', 'fake');
    await page.getByTestId('brief').fill(BRIEF);
    await page.getByTestId('ab-test').check();
    await page.getByTestId('generate').click();
    await expect(page.getByTestId('sms-text')).not.toBeEmpty();
    await expect(page.getByTestId('generation-status')).toHaveText('İçerik yazılıyor…');
    await page.screenshot({ path: testInfo.outputPath('new-brief-streaming.png'), fullPage: true });
    await page.waitForURL(/\/campaigns\/\d+$/u);
    const id = Number(/\/campaigns\/(\d+)$/u.exec(page.url())?.[1]);
    const response = await request.get(`/api/campaigns/${id}`);
    expect(response.ok()).toBe(true);
    const { data } = (await response.json()) as {
        data: { revision: Texts & { en: Texts; b: Texts & { en: Texts }; rule: { conditions: unknown[] } } };
    };
    expect(data.revision.rule.conditions).toEqual([
        { type: 'city', equals: 'Ankara' },
        { type: 'activity', event: 'cart_add', happened: true, within_days: 15 },
        { type: 'activity', event: 'purchase', happened: false, within_days: 15 },
    ]);
    for (const variant of ['a', 'b']) {
        await page.getByTestId(`variant-tab-${variant}`).click();
        for (const language of ['tr', 'en']) {
            await page.getByTestId(`language-tab-${language}`).click();
            await expect(page.getByTestId('edit-sms')).toHaveValue(/SEPET17/u);
            expect(await page.getByTestId('edit-sms').inputValue()).toMatch(/%17|17%/u);
        }
    }
    await page.getByTestId('approve').click();
    await expect(page.getByTestId('approval-dialog')).toBeVisible();
    await page.screenshot({ path: testInfo.outputPath('new-brief-confirmation.png'), fullPage: true });
    await page.getByTestId('approval-dialog-confirm').click();
    await page.waitForURL(/\/campaigns\/\d+\/delivery$/u);
    await expect(page.getByTestId('delivery-state')).toHaveAttribute('data-state', 'done', { timeout: 30_000 });

    const accepted = await request.get(`${PROVIDER}/v1/messages?campaign_id=${id}`);
    expect(accepted.ok()).toBe(true);
    const messages = ((await accepted.json()) as { data: { channel: string; to: string; body: string }[] }).data;
    // Only Ankara's K5/Elif matches, not the four people in the original Istanbul example.
    expect(messages.map(({ channel, to }) => `${channel}:${to}`).sort()).toEqual([
        'email:k5@example.com',
        'sms:+9990000000005',
    ]);
    for (const message of messages) {
        expect(message.body).toContain('Elif');
        expect(message.body).toContain('%17');
        expect(message.body).toContain('SEPET17');
        expect(message.body).not.toContain('%30');
    }
    await page.screenshot({ path: testInfo.outputPath('new-brief-delivered.png'), fullPage: true });
});

test('extra targeting and a broken mock stream cannot save a campaign', async ({ page, request }) => {
    const sql = await isolatedDatabase();
    try {
        const count = async () =>
            Number((await sql<{ count: number }[]>`select count(*)::int as count from campaigns`)[0]?.count);
        const before = await count();
        await page.goto('/');
        await page.getByTestId('brief').fill(`${BRIEF} Sadece 30 yaş üstü olsun.`);
        const callsBefore = (await (await request.get(`${FAKE}/calls`)).json()) as { id: string }[];
        const known = new Set(callsBefore.map((call) => call.id));
        await page.getByTestId('generate').click();
        await expect(page.getByTestId('generation-error')).toHaveAttribute('data-code', 'needs_changes');
        const callsAfter = (await (await request.get(`${FAKE}/calls`)).json()) as { id: string; task: string }[];
        expect(callsAfter.filter((call) => !known.has(call.id)).map((call) => call.task)).toEqual(['audience']);
        expect(await count()).toBe(before);
        await page.getByTestId('brief').fill(`${BRIEF} #drop`);
        await page.getByTestId('generate').click();
        await expect(page.getByTestId('generation-error')).toHaveAttribute('data-code', 'incomplete');
        expect(await count()).toBe(before);
    } finally {
        await sql.end();
    }
});

test('concurrent mock calls use their own brief and backend city context', async ({ request }) => {
    const results = await Promise.all(
        [
            { city: 'Edirne', days: 9 },
            { city: 'Sivas', days: 12 },
        ].map(async ({ city, days }) => {
            const response = await request.post(`${FAKE}/v1/messages`, {
                data: {
                    model: 'mock',
                    system: `# Task: audience rule\nValid cities: ${city}.`,
                    messages: [
                        {
                            role: 'user',
                            content: `<brief>${city}'deki son ${days} günde alışveriş yapanlara teşekkür mesajı gönder.</brief>`,
                        },
                    ],
                },
            });
            expect(response.ok()).toBe(true);
            const body = (await response.json()) as { content: { text: string }[] };
            return JSON.parse(body.content[0]?.text ?? '') as { rule: { conditions: unknown[] } };
        }),
    );
    expect(results.map((answer) => answer.rule.conditions)).toEqual([
        [
            { type: 'city', equals: 'Edirne' },
            { type: 'activity', event: 'purchase', happened: true, within_days: 9 },
        ],
        [
            { type: 'city', equals: 'Sivas' },
            { type: 'activity', event: 'purchase', happened: true, within_days: 12 },
        ],
    ]);
});

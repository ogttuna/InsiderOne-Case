import { expect, test } from '@playwright/test';
import { isolatedDatabase } from './isolated-database';

const PROVIDER = process.env.E2E_PROVIDER_URL ?? 'http://mock-provider:8090';
const BRIEF =
    "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması gönder. Samimi ama kısa olsun.";

test('SMS parts follow personalisation, language and variant, without changing the character limit or delivery count', async ({
    page,
    request,
}, testInfo) => {
    const db = await isolatedDatabase();
    const ref = `e2e-sms-parts-${Date.now()}`;
    try {
        await db`
            with shopper as (
                insert into recipients (external_ref, first_name, last_name, email, phone, city, locale, sms_consent, email_consent, created_at, updated_at)
                values (${ref}, 'Ian', 'Tester', ${`${ref}@example.com`}, '+9990000088877', 'İstanbul', 'en-GB', true, true, now(), now())
                returning id
            )
            insert into recipient_events (recipient_id, type, occurred_at)
            select shopper.id, 'cart_add', d.reference_date::timestamptz - interval '2 days' from shopper, demo_settings d where d.id = 1`;
        await page.goto('/');
        await expect(page.getByTestId('claude-mode')).toHaveAttribute('data-mode', 'fake');
        await page.getByTestId('brief').fill(BRIEF);
        await page.getByTestId('ab-test').check();
        await page.getByTestId('generate').click();
        await expect(page.getByTestId('sms-text-segments')).toContainText('Şablon tahmini');
        await page.waitForURL(/\/campaigns\/\d+$/u);
        const id = Number(/\/campaigns\/(\d+)$/u.exec(page.url())?.[1]);
        const details = await request.get(`/api/campaigns/${id}`);
        expect(details.ok()).toBe(true);
        const { data } = (await details.json()) as { data: { samples: { id: number; first_name: string }[] } };
        const person = (name: string) => String(data.samples.find((member) => member.first_name === name)?.id);
        const template = 'A'.repeat(67) + '{{first_name}}';
        await page.getByTestId('edit-sms').fill(template);
        await expect(page.getByTestId('sms-template-segments')).toHaveAttribute('data-encoding', 'GSM-7');
        await expect(page.getByTestId('sms-template-segments')).toHaveAttribute('data-segments', '1');
        await page.getByTestId('preview-recipient').selectOption(person('Mehmet'));
        await expect(page.getByTestId('preview-sms-segments')).toHaveAttribute('data-encoding', 'GSM-7');
        await expect(page.getByTestId('preview-sms-segments')).toHaveAttribute('data-units', '73');
        await page.getByTestId('preview-recipient').selectOption(person('Ayşe'));
        await expect(page.getByTestId('preview-sms-segments')).toHaveAttribute('data-encoding', 'UCS-2');
        await expect(page.getByTestId('preview-sms-segments')).toHaveAttribute('data-units', '71');
        await expect(page.getByTestId('preview-sms-segments')).toHaveAttribute('data-segments', '2');
        await expect(page.getByTestId('sms-audience-segments')).toContainText('1 alıcıda birden fazla parça');
        await page.screenshot({ path: testInfo.outputPath('personalised-sms-parts.png'), fullPage: true });

        // 160 visible characters remain valid even when the message takes several SMS parts. 161 is still rejected.
        await page.getByTestId('edit-sms').fill('ş'.repeat(160));
        await expect(page.getByTestId('preview-sms-segments')).toHaveAttribute('data-segments', '3');
        await page.getByTestId('save').click();
        await expect(page.getByTestId('notice')).toContainText('Revizyon 2 kaydedildi');
        await page.getByTestId('edit-sms').fill('ş'.repeat(161));
        await expect(page.getByTestId('errors-sms')).toContainText('160');
        await expect(page.getByTestId('approve')).toBeDisabled();
        await page.getByTestId('edit-sms').fill(template);
        await page.getByTestId('variant-tab-b').click();
        await page.getByTestId('language-tab-en').click();
        await page.getByTestId('edit-sms').fill('😀'.repeat(36));
        await page.getByTestId('preview-recipient').selectOption(person('Ian'));
        await expect(page.getByTestId('preview-sms-segments')).toHaveAttribute('data-units', '72');
        await expect(page.getByTestId('preview-sms-segments')).toHaveAttribute('data-segments', '2');
        await expect(page.getByTestId('sms-counter')).toContainText('36 karakter');
        await expect(page.getByTestId('sms-audience-segments')).toContainText('1 alıcıda birden fazla parça');
        await page.setViewportSize({ width: 390, height: 844 });
        await page.screenshot({ path: testInfo.outputPath('english-b-sms-parts-mobile.png'), fullPage: true });
        await page.getByTestId('save').click();
        await expect(page.getByTestId('notice')).toContainText('Revizyon 3 kaydedildi');
        await page.getByTestId('approve').click();
        await page.getByTestId('approval-dialog-confirm').click();
        await page.waitForURL(/\/campaigns\/\d+\/delivery$/u);
        await expect(page.getByTestId('delivery-state')).toHaveAttribute('data-state', 'done', { timeout: 30_000 });
        const accepted = await request.get(`${PROVIDER}/v1/messages?campaign_id=${id}`);
        expect(accepted.ok()).toBe(true);
        const messages = ((await accepted.json()) as { data: { channel: string; to: string; body: string }[] }).data;
        // Two SMS + two emails in the reference data, plus Ian's two channels. No per-segment jobs or requests.
        expect(messages).toHaveLength(6);
        expect(new Set(messages.map(({ channel, to }) => `${channel}:${to}`)).size).toBe(6);
        const stored = await db<
            { address: string; body: string }[]
        >`select address, body from messages where campaign_id = ${id}`;
        for (const message of messages) {
            expect(stored.find((row) => row.address === message.to)?.body).toBe(message.body);
        }
    } finally {
        await db`delete from recipients where external_ref = ${ref}`;
        await db.end();
    }
});

import { expect, test, type APIRequestContext } from '@playwright/test';
import { isolatedDatabase } from './isolated-database';

// Content in the recipient's language (DECISIONS.md §26) on the isolated stack of compose.e2e.yaml. Two shoppers are
// added to the reference dataset for this test only: Emma, whose locale is `en-GB`, and Hans, whose locale `de` is not
// supported. The fake Claude service writes Turkish and English texts; the screens show which language each person
// gets; an edit of the English text is what Emma receives, and Hans gets Turkish.

const PROVIDER = process.env.E2E_PROVIDER_URL ?? 'http://mock-provider:8090';
const BRIEF =
    "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması " +
    'gönder. Samimi ama kısa olsun.';
const EN_SMS = 'E2E EN: {{first_name}}, your cart is waiting with 30% off today.';

interface MessageTexts {
    sms: { text: string };
    email: { subject: string; body: string };
}

interface Member {
    id: number;
    first_name: string;
    last_name: string;
    city: string;
    phone: string | null;
    email: string | null;
}

interface Campaign {
    revision: MessageTexts & { number: number; en: MessageTexts };
    samples: Member[];
}

interface Accepted {
    to: string;
    subject: string | null;
    body: string;
}

async function json<T>(request: APIRequestContext, url: string): Promise<T> {
    const response = await request.get(url);
    expect(response.ok()).toBe(true);
    return ((await response.json()) as { data: T }).data;
}

/** A template with one person's values filled in, as the backend fills it (MessageTemplate). */
function fill(template: string, member: Member): string {
    return template
        .replaceAll('{{first_name}}', member.first_name)
        .replaceAll('{{last_name}}', member.last_name)
        .replaceAll('{{city}}', member.city);
}

test('each person gets the language of their locale; the preview says which, and why', async ({ page, request }) => {
    const db = await isolatedDatabase();
    const run = `e2e-lang-${Date.now()}`;
    // An İstanbul shopper who added to cart two days before the reference date, with both channels: matches the
    // example rule.
    const addShopper = async (n: number, firstName: string, locale: string): Promise<void> => {
        await db`
            with shopper as (
                insert into recipients (external_ref, first_name, last_name, email, phone, city, locale, sms_consent, email_consent, created_at, updated_at)
                values (${`${run}-${n}`}, ${firstName}, 'Tester', ${`${run}-${n}@example.com`}, ${`+99900000888${n}`}, 'İstanbul', ${locale}, true, true, now(), now())
                returning id
            )
            insert into recipient_events (recipient_id, type, occurred_at)
            select shopper.id, 'cart_add', d.reference_date::timestamptz - interval '2 days' from shopper, demo_settings d where d.id = 1`;
    };
    try {
        await addShopper(1, 'Emma', 'en-GB');
        await addShopper(2, 'Hans', 'de');

        // The generation screen streams both languages; the English tab shows the English drafts as they arrive.
        await page.goto('/');
        await page.getByTestId('brief').fill(BRIEF);
        await page.getByTestId('generate').click();
        await page.getByTestId('draft-language-en').click();
        await expect(page.getByTestId('sms-text-en')).toContainText('Hi {{first_name}}', { timeout: 30_000 });
        await page.waitForURL(/\/campaigns\/\d+$/u, { timeout: 30_000 });
        const id = Number(/\/campaigns\/(\d+)$/u.exec(page.url())?.[1]);
        const generated = await json<Campaign>(request, `/api/campaigns/${id}`);
        expect(generated.revision.en.sms.text).toContain('Hi {{first_name}}');

        // Who gets which language: Emma English; K1–K3 and Hans Turkish, Hans because "de" is not supported.
        await expect(page.getByTestId('languages')).toHaveAttribute('data-en', '1');
        await expect(page.getByTestId('languages')).toHaveAttribute('data-tr', '4');
        await expect(page.getByTestId('languages')).toHaveAttribute('data-fallback', '1');
        const people = Object.fromEntries(generated.samples.map((member) => [member.first_name, member]));
        const [emma, hans] = [people['Emma'], people['Hans']];
        if (emma === undefined || hans === undefined) {
            throw new Error('The shoppers of this test are not in the sample.');
        }

        // The preview of Hans: Turkish, and why.
        await page.getByTestId('preview-recipient').selectOption(String(hans.id));
        await expect(page.getByTestId('preview-language')).toHaveAttribute('data-language', 'tr');
        await expect(page.getByTestId('preview-language')).toHaveAttribute('data-fallback', 'true');
        await expect(page.getByTestId('preview-language')).toContainText('„de“ desteklenmiyor');
        await expect(page.getByTestId('preview-sms')).toHaveText(fill(generated.revision.sms.text, hans));

        // Edit the English SMS; the preview of Emma shows it, in English, before it is saved.
        await page.getByTestId('language-tab-en').click();
        await expect(page.getByTestId('edit-sms')).toHaveValue(generated.revision.en.sms.text);
        await page.getByTestId('edit-sms').fill(EN_SMS);
        await page.getByTestId('preview-recipient').selectOption(String(emma.id));
        await expect(page.getByTestId('preview-language')).toHaveAttribute('data-language', 'en');
        await expect(page.getByTestId('preview-language')).toContainText('„en-GB“');
        await expect(page.getByTestId('preview-sms')).toHaveText(fill(EN_SMS, emma));
        await expect(page.getByTestId('language-tab-en')).toContainText('İngilizce');
        await expect(page.getByTestId('approve')).toBeDisabled();
        await page.getByTestId('save').click();
        await expect(page.getByTestId('notice')).toContainText('Revizyon 2 kaydedildi');

        // On the Turkish tab, a person who gets English offers to open the English text.
        await page.getByTestId('language-tab-tr').click();
        await expect(page.getByTestId('edit-sms')).toHaveValue(generated.revision.sms.text);
        await page.getByTestId('show-recipient-language').click();
        await expect(page.getByTestId('language-tab-en')).toHaveAttribute('aria-selected', 'true');

        // Approve and follow the delivery to its end: every message carries its language.
        await page.getByTestId('approve').click();
        await page.getByTestId('approval-dialog-confirm').click();
        await page.waitForURL(/\/campaigns\/\d+\/delivery$/u);
        await expect(page.getByTestId('delivery-state')).toHaveAttribute('data-state', 'done', { timeout: 60_000 });
        await expect(page.locator(`[data-testid="message-row"][data-address="${emma.phone}"]`)).toHaveAttribute(
            'data-language',
            'en',
        );
        await expect(page.locator(`[data-testid="message-row"][data-address="${hans.phone}"]`)).toHaveAttribute(
            'data-language',
            'tr',
        );

        // What the provider received: Emma the edited English SMS and the English email; Hans the Turkish texts.
        const response = await request.get(`${PROVIDER}/v1/messages?campaign_id=${id}`);
        expect(response.ok()).toBe(true);
        const received = ((await response.json()) as { data: Accepted[] }).data;
        const to = (address: string | null) => received.filter((message) => message.to === address);
        expect(to(emma.phone).map((message) => message.body)).toEqual([fill(EN_SMS, emma)]);
        expect(to(emma.email).map((message) => message.subject)).toEqual([
            fill(generated.revision.en.email.subject, emma),
        ]);
        expect(to(hans.phone).map((message) => message.body)).toEqual([fill(generated.revision.sms.text, hans)]);
        expect(to(hans.email).map((message) => message.subject)).toEqual([
            fill(generated.revision.email.subject, hans),
        ]);
    } finally {
        // Only this test's own recipients (their events go with them): other tests expect the reference dataset.
        await db`delete from recipients where external_ref like ${`${run}-%`}`;
        await db.end();
    }
});

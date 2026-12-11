import { expect, test, type APIRequestContext } from '@playwright/test';

// A/B content (DECISIONS.md §25) on the isolated stack of compose.e2e.yaml with the reference dataset
// (docs/ACCEPTANCE.md): the fake Claude service writes two variants, variant B is edited and saved, both are previewed
// and approved together, the audience is split per person, everyone gets one variant on both channels, and the
// dashboard shows the results per variant.

const PROVIDER = process.env.E2E_PROVIDER_URL ?? 'http://mock-provider:8090';
const BRIEF =
    "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması " +
    'gönder. Samimi ama kısa olsun.';
const B_SUBJECT = 'E2E B {{first_name}}: sepetin %30 indirimle seni bekliyor';

interface Texts {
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
    ab_test: boolean;
    revision: Texts & { number: number; b: Texts | null };
    samples: Member[];
}

interface Accepted {
    channel: 'sms' | 'email';
    to: string;
    subject: string | null;
    body: string;
}

interface Delivery {
    variants: Record<'a' | 'b', { people: number; total: number; sent: number }> | null;
    messages: { recipient_name: string; channel: 'sms' | 'email'; variant: 'a' | 'b' | null }[];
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

test('an A/B campaign is edited, previewed and approved as two variants, each person getting one', async ({
    page,
    request,
}) => {
    // Generate both variants in one generation; a successful generation opens the saved campaign.
    await page.goto('/');
    await page.getByTestId('brief').fill(BRIEF);
    await page.getByTestId('ab-test').check();
    await page.getByTestId('generate').click();
    await page.waitForURL(/\/campaigns\/\d+$/u, { timeout: 30_000 });
    const id = Number(/\/campaigns\/(\d+)$/u.exec(page.url())?.[1]);
    const generated = await json<Campaign>(request, `/api/campaigns/${id}`);
    const variantB = generated.revision.b;
    expect(generated.ab_test).toBe(true);
    expect(variantB).not.toBeNull();
    expect(variantB?.sms.text).not.toBe(generated.revision.sms.text);
    await expect(page.getByTestId('ab-badge')).toBeVisible();

    // The split, per person, before approval: K1 (both channels) and K2 (SMS only) get A, K3 (email only) gets B.
    await expect(page.getByTestId('split')).toHaveAttribute('data-a', '2');
    await expect(page.getByTestId('split')).toHaveAttribute('data-b', '1');

    // Variant A is on screen first; variant B is its own tab, with its own texts.
    await expect(page.getByTestId('edit-sms')).toHaveValue(generated.revision.sms.text);
    await page.getByTestId('variant-tab-b').click();
    await expect(page.getByTestId('edit-sms')).toHaveValue(variantB?.sms.text ?? '');

    // An unsaved edit of B alone blocks approval; saving it makes revision 2 with A unchanged.
    await page.getByTestId('edit-subject').fill(B_SUBJECT);
    await expect(page.getByTestId('dirty-state')).toHaveAttribute('data-dirty', 'true');
    await expect(page.getByTestId('approve')).toBeDisabled();
    await page.getByTestId('save').click();
    await expect(page.getByTestId('notice')).toContainText('Revizyon 2 kaydedildi');
    await page.getByTestId('variant-tab-a').click();
    await expect(page.getByTestId('edit-subject')).toHaveValue(generated.revision.email.subject);
    const saved = await json<Campaign>(request, `/api/campaigns/${id}`);
    expect([saved.revision.number, saved.revision.b?.email.subject, saved.revision.email.subject]).toEqual([
        2,
        B_SUBJECT,
        generated.revision.email.subject,
    ]);

    // Previewing Zeynep (K3) on variant A: the screen says she gets B and offers to show it; B is filled in for her.
    const people = Object.fromEntries(saved.samples.map((member) => [member.first_name, member]));
    const [ayse, mehmet, zeynep] = [people['Ayşe'], people['Mehmet'], people['Zeynep']];
    if (ayse === undefined || mehmet === undefined || zeynep === undefined) {
        throw new Error('The reference dataset is not loaded.');
    }
    await page.getByTestId('preview-recipient').selectOption(String(zeynep.id));
    await expect(page.getByTestId('preview-variant')).toHaveAttribute('data-variant', 'b');
    await page.getByTestId('show-recipient-variant').click();
    await expect(page.getByTestId('variant-tab-b')).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByTestId('preview-subject')).toHaveText(fill(B_SUBJECT, zeynep));

    // Approve both variants together and follow the delivery to its end.
    await page.getByTestId('approve').click();
    await page.getByTestId('approval-dialog-confirm').click();
    await page.waitForURL(/\/campaigns\/\d+\/delivery$/u);
    await expect(page.getByTestId('delivery-state')).toHaveAttribute('data-state', 'done', { timeout: 60_000 });

    // Results per variant: A is K1's SMS and email and K2's SMS, B is K3's email.
    for (const [key, people, total] of [
        ['a', '2', '3'],
        ['b', '1', '1'],
    ] as const) {
        const card = page.getByTestId(`variant-${key}`);
        await expect(card).toHaveAttribute('data-people', people);
        await expect(card).toHaveAttribute('data-total', total);
        await expect(card).toHaveAttribute('data-sent', total);
    }
    await expect(page.locator('[data-testid="message-row"][data-variant="b"]')).toHaveCount(1);

    // Every person has one variant on every channel.
    const report = await json<Delivery>(request, `/api/campaigns/${id}/delivery`);
    const byPerson: Record<string, string[]> = {};
    for (const message of report.messages) {
        const seen = (byPerson[message.recipient_name] ??= []);
        if (!seen.includes(`${message.variant}`)) {
            seen.push(`${message.variant}`);
        }
    }
    const name = (member: Member) => `${member.first_name} ${member.last_name}`;
    expect(byPerson).toEqual({ [name(ayse)]: ['a'], [name(mehmet)]: ['a'], [name(zeynep)]: ['b'] });

    // What the provider received: each person their own variant's text, filled in with their values.
    const response = await request.get(`${PROVIDER}/v1/messages?campaign_id=${id}`);
    expect(response.ok()).toBe(true);
    const received = ((await response.json()) as { data: Accepted[] }).data;
    const to = (address: string | null) => received.filter((message) => message.to === address);
    expect(received).toHaveLength(4);
    expect(to(ayse.phone).map((message) => message.body)).toEqual([fill(saved.revision.sms.text, ayse)]);
    expect(to(ayse.email).map((message) => message.subject)).toEqual([fill(saved.revision.email.subject, ayse)]);
    expect(to(mehmet.phone).map((message) => message.body)).toEqual([fill(saved.revision.sms.text, mehmet)]);
    expect(to(zeynep.email).map((message) => [message.subject, message.body])).toEqual([
        [fill(B_SUBJECT, zeynep), fill(variantB?.email.body ?? '', zeynep)],
    ]);
});

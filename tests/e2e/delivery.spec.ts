import { expect, test, type APIRequestContext, type Route } from '@playwright/test';

// The whole campaign in a browser (PLAN Stage 8, T-16), on the isolated stack of compose.e2e.yaml with only the
// reference dataset (docs/ACCEPTANCE.md): the example brief → fake Claude draft → edited SMS → approval → live
// dashboard → what the mock provider actually received.

const PROVIDER = process.env.E2E_PROVIDER_URL ?? 'http://mock-provider:8090';
const BRIEF =
    "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması " +
    'gönder. Samimi ama kısa olsun.';
const EDITED_SMS = 'E2E {{first_name}}: sepetindeki ürünler %30 indirimle seni bekliyor!';
const personal = (name: string) => EDITED_SMS.replace('{{first_name}}', name);

interface Accepted {
    channel: 'sms' | 'email';
    to: string;
    subject: string | null;
    body: string;
    idempotency_key: string;
}

async function received(request: APIRequestContext, campaign: number): Promise<Accepted[]> {
    const response = await request.get(`${PROVIDER}/v1/messages?campaign_id=${campaign}`);
    expect(response.ok()).toBe(true);
    return ((await response.json()) as { data: Accepted[] }).data;
}

async function sendCalls(request: APIRequestContext, campaign: number): Promise<number> {
    const stats = (await (await request.get(`${PROVIDER}/_stats?campaign_id=${campaign}`)).json()) as Record<
        'sms' | 'email',
        { calls: number }
    >;
    return stats.sms.calls + stats.email.calls;
}

async function provider(request: APIRequestContext, settings: Record<string, number>): Promise<void> {
    expect((await request.put(`${PROVIDER}/_control`, { data: settings })).ok()).toBe(true);
}

test.afterEach(async ({ request }) => {
    await provider(request, { slow_rate: 0, rate_limited_rate: 0 });
});

test('more than six provider 429s wait without spending send attempts and are shown separately', async ({
    page,
    request,
}) => {
    await page.goto('/');
    await page.getByTestId('brief').fill(BRIEF);
    await page.getByTestId('generate').click();
    await page.waitForURL(/\/campaigns\/\d+$/u, { timeout: 30_000 });
    const campaign = Number(/\/campaigns\/(\d+)$/u.exec(page.url())?.[1]);
    await provider(request, { rate_limited_rate: 1, retry_after_seconds: 1 });

    await page.getByTestId('approve').click();
    await page.getByTestId('approval-dialog-confirm').click();
    await page.waitForURL(new RegExp(`/campaigns/${campaign}/delivery$`, 'u'));

    interface MessageCounts {
        address: string;
        status: string;
        attempts: number;
        rate_limited_attempts: number;
        counted_attempts: number;
    }
    async function messages(): Promise<MessageCounts[]> {
        const response = await request.get(`/api/campaigns/${campaign}/delivery`);
        expect(response.ok()).toBe(true);
        return ((await response.json()) as { data: { messages: MessageCounts[] } }).data.messages;
    }

    await expect
        .poll(async () => Math.max(...(await messages()).map((message) => message.rate_limited_attempts)), {
            timeout: 50_000,
        })
        .toBeGreaterThanOrEqual(7);
    const waiting = await messages();
    expect(waiting).toHaveLength(4);
    expect(waiting.every((message) => !['failed', 'unknown', 'sent'].includes(message.status))).toBe(true);
    const throttled = waiting.find((message) => message.rate_limited_attempts >= 7);
    expect(throttled).toBeDefined();
    await page.getByTestId('refresh').click();
    await expect(page.locator(`[data-testid="message-row"][data-address="${throttled?.address}"]`)).toContainText(
        'kez 429',
    );

    await provider(request, { rate_limited_rate: 0 });
    await expect(page.getByTestId('delivery-state')).toHaveAttribute('data-state', 'done', { timeout: 30_000 });
    const finished = await messages();
    for (const message of finished) {
        expect(message.status).toBe('sent');
        expect(message.counted_attempts).toBe(1);
        expect(message.attempts).toBe(message.rate_limited_attempts + 1);
    }
    const accepted = await received(request, campaign);
    expect(accepted).toHaveLength(4);
    expect(new Set(accepted.map((message) => message.idempotency_key)).size).toBe(4);
    await expect(page.getByTestId('message-attempts').first()).toContainText('1 deneme');
});

test('an edited and approved campaign reaches the provider once per person and channel, as previewed', async ({
    page,
    request,
}) => {
    // Generate the draft with the fake Claude service; a successful generation opens the saved campaign.
    await page.goto('/');
    await page.getByTestId('brief').fill(BRIEF);
    await page.getByTestId('generate').click();
    await page.waitForURL(/\/campaigns\/\d+$/u, { timeout: 30_000 });
    const campaign = Number(/\/campaigns\/(\d+)$/u.exec(page.url())?.[1]);

    // The reference audience: K1 Ayşe and K2 Mehmet by SMS, K1 and K3 Zeynep by email (KT-1, KT-4).
    await expect(page.getByTestId('count-SMS')).toHaveText('2');
    await expect(page.getByTestId('count-E-posta')).toHaveText('2');

    // Change the SMS, save it as revision 2 and check the preview for Ayşe.
    await page.getByTestId('edit-sms').fill(EDITED_SMS);
    await page.getByTestId('save').click();
    await expect(page.getByTestId('notice')).toContainText('Revizyon 2 kaydedildi');
    await expect(page.getByTestId('campaign-state')).toHaveAttribute('data-revision', '2');
    await expect(page.getByTestId('preview-sms')).toContainText(personal('Ayşe'));

    // Sending takes a moment per call, so the dashboard shows it in progress.
    await provider(request, { slow_rate: 1, slow_ms: 1500 });

    // The first dashboard answer is held back and handed over late, after newer ones (see below).
    let releaseFirst: () => void = () => {};
    const released = new Promise<void>((resolve) => (releaseFirst = resolve));
    let held: { state: string; pending: number } | null = null;
    let deliveredLate = false;
    await page.route(`**/api/campaigns/${campaign}/delivery`, async (route: Route) => {
        if (held !== null) {
            return route.continue();
        }
        const response = await route.fetch();
        const body = (await response.json()) as { data: { state: string; pending: number } };
        held = body.data;
        await released;
        await route.fulfill({ response, json: body });
        deliveredLate = true;
    });

    await page.getByTestId('approve').click();

    await page.getByTestId('approval-dialog-confirm').click();
    await page.waitForURL(new RegExp(`/campaigns/${campaign}/delivery$`, 'u'));

    // The held answer was computed while nothing had finished yet.
    await expect.poll(() => held).not.toBeNull();
    expect(held).toMatchObject({ state: 'sending', pending: 4 });

    // A newer request goes through and the dashboard follows the delivery to its end; polling then stops.
    await page.getByTestId('refresh').click();
    const state = page.getByTestId('delivery-state');
    await expect(state).toHaveAttribute('data-state', 'done', { timeout: 60_000 });
    await expect(page.getByTestId('polling')).toHaveAttribute('data-active', 'false');
    await expect(page.getByTestId('channel-sms')).toHaveAttribute('data-sent', '2');
    await expect(page.getByTestId('channel-email')).toHaveAttribute('data-sent', '2');

    // The old answer arrives now; it must not take the dashboard back to "sending".
    releaseFirst();
    await expect.poll(() => deliveredLate).toBe(true);
    await page.waitForTimeout(500);
    await expect(state).toHaveAttribute('data-state', 'done');
    await expect(state).toHaveAttribute('data-pending', '0');
    await page.unroute(`**/api/campaigns/${campaign}/delivery`);

    // Exactly 2 SMS and 2 emails arrived, the SMS with the edited text filled in for each person (ON-7).
    const messages = await received(request, campaign);
    const sms = messages.filter((message) => message.channel === 'sms').map((m) => [m.to, m.body]);
    const email = messages.filter((message) => message.channel === 'email').map((m) => [m.to, m.subject]);
    expect(sms.sort()).toEqual([
        ['+9990000000001', personal('Ayşe')],
        ['+9990000000002', personal('Mehmet')],
    ]);
    expect(email.map(([to]) => to).sort()).toEqual(['k1@example.com', 'k3@example.com']);
    expect(new Set(messages.map((message) => message.idempotency_key)).size).toBe(4);

    // The dashboard shows what was sent.
    await expect(page.getByTestId('message-row')).toHaveCount(4);
    await expect(
        page.locator('[data-testid="message-row"][data-address="+9990000000002"] [data-testid="message-body"]'),
    ).toHaveText(personal('Mehmet'));

    // Reloading continues where the delivery is, and nothing is sent again.
    const calls = await sendCalls(request, campaign);
    await page.reload();
    await expect(state).toHaveAttribute('data-state', 'done');
    await expect(page.getByTestId('polling')).toHaveAttribute('data-active', 'false');
    await page.waitForTimeout(2_000);
    expect(await sendCalls(request, campaign)).toBe(calls);
    expect(await received(request, campaign)).toHaveLength(4);

    // The approved campaign's page still previews with the approved audience and links to the dashboard.
    await page.goto(`/campaigns/${campaign}`);
    await expect(page.getByTestId('approved')).toBeVisible();
    await expect(page.getByTestId('preview-sms')).toContainText(personal('Ayşe'));
    await page.getByTestId('delivery-link').click();
    await expect(page).toHaveURL(new RegExp(`/campaigns/${campaign}/delivery$`, 'u'));
});

test('a lost approval answer is checked with the server; the dashboard survives a reload and a closed tab', async ({
    browser,
    request,
}) => {
    // The provider answers every call with 429 for now: the delivery stays in progress until it is switched off.
    await provider(request, { rate_limited_rate: 1, retry_after_seconds: 2 });
    const page = await browser.newPage();
    await page.goto('/');
    await page.getByTestId('brief').fill(BRIEF);
    await page.getByTestId('generate').click();
    await page.waitForURL(/\/campaigns\/\d+$/u, { timeout: 30_000 });
    const campaign = Number(/\/campaigns\/(\d+)$/u.exec(page.url())?.[1]);

    // The approval reaches the server, but its answer is lost on the way back. The screen must not say "not
    // approved": it asks the server, finds the campaign approved and follows the delivery.
    let approvals = 0;
    await page.route(`**/api/campaigns/${campaign}/approval`, async (route: Route) => {
        approvals++;
        await route.fetch();
        await route.abort('connectionreset');
    });
    await page.getByTestId('approve').click();
    await page.getByTestId('approval-dialog-confirm').click();
    await page.waitForURL(new RegExp(`/campaigns/${campaign}/delivery$`, 'u'));
    expect(approvals).toBe(1);
    await page.unroute(`**/api/campaigns/${campaign}/approval`);

    const state = page.getByTestId('delivery-state');
    await expect(state).toHaveAttribute('data-state', 'sending');
    await expect(page.locator('[data-testid="message-row"][data-status="retrying"]').first()).toBeVisible({
        timeout: 15_000,
    });

    // A reload during sending shows the server's state again and keeps following it (TK-2).
    await page.reload();
    await expect(state).toHaveAttribute('data-state', 'sending');
    await expect(state).toHaveAttribute('data-total', '4');
    await expect(page.getByTestId('polling')).toHaveAttribute('data-active', 'true');

    // The tab is closed; the delivery goes on without it once the provider accepts again (TK-6).
    await page.close();
    await provider(request, { rate_limited_rate: 0 });
    await expect.poll(async () => (await received(request, campaign)).length, { timeout: 60_000 }).toBe(4);

    const reopened = await browser.newPage();
    const asked: string[] = [];
    reopened.on('request', (r) => {
        if (r.url().endsWith(`/api/campaigns/${campaign}/delivery`)) asked.push(r.url());
    });
    await reopened.goto(`/campaigns/${campaign}/delivery`);
    await expect(reopened.getByTestId('delivery-state')).toHaveAttribute('data-state', 'done', { timeout: 30_000 });
    await expect(reopened.getByTestId('channel-sms')).toHaveAttribute('data-sent', '2');
    await expect(reopened.getByTestId('channel-email')).toHaveAttribute('data-sent', '2');

    // Delivery is over: no further requests (TK-1). The 429s were retried, nothing arrived twice (GN-5).
    const before = asked.length;
    await reopened.waitForTimeout(3_000);
    expect(asked.length).toBe(before);
    await expect(reopened.getByTestId('polling')).toHaveAttribute('data-active', 'false');
    const messages = await received(request, campaign);
    expect(new Set(messages.map((message) => `${message.channel} ${message.to}`)).size).toBe(4);
    // The first call on each channel was certainly answered with 429, so each channel shows a retried message.
    for (const channel of ['sms', 'email']) {
        const retried = reopened.locator(`[data-testid="channel-${channel}"] [data-count="retried"]`);
        expect(Number(await retried.textContent())).toBeGreaterThanOrEqual(1);
    }
});

test('the longest texts the screen accepts arrive whole: 40 family emoji in the subject, 12,000 "ğ" in the body', async ({
    page,
    request,
}) => {
    const subject = '👨‍👩‍👧‍👦'.repeat(40);
    const body = 'ğ'.repeat(12_000);
    await page.goto('/');
    await page.getByTestId('brief').fill(BRIEF);
    await page.getByTestId('generate').click();
    await page.waitForURL(/\/campaigns\/\d+$/u, { timeout: 30_000 });
    const campaign = Number(/\/campaigns\/(\d+)$/u.exec(page.url())?.[1]);

    // One character each on screen: 40 of the subject's 80.
    await page.getByTestId('edit-subject').fill(subject);
    await page.getByTestId('edit-body').fill(body);
    await expect(page.getByTestId('subject-counter')).toContainText('40 / 80');
    await page.getByTestId('save').click();
    await expect(page.getByTestId('notice')).toContainText('Revizyon 2 kaydedildi');

    await page.getByTestId('approve').click();

    await page.getByTestId('approval-dialog-confirm').click();
    await page.waitForURL(new RegExp(`/campaigns/${campaign}/delivery$`, 'u'));
    await expect(page.getByTestId('delivery-state')).toHaveAttribute('data-state', 'done', { timeout: 60_000 });
    await expect(page.getByTestId('channel-email')).toHaveAttribute('data-sent', '2');
    await expect(page.getByTestId('channel-email')).toHaveAttribute('data-total', '2');

    // Exactly what was approved, character for character.
    const emails = (await received(request, campaign)).filter((message) => message.channel === 'email');
    expect(emails).toHaveLength(2);
    for (const email of emails) {
        expect(email.subject === subject && email.body === body).toBe(true);
    }
    await expect(
        page.locator('[data-testid="message-row"][data-channel="email"] [data-testid="message-subject"]').first(),
    ).toHaveText(subject);
});

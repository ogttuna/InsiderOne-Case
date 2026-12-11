import { expect, test, type APIRequestContext, type Page } from '@playwright/test';

// Scheduled sending (DECISIONS.md §24) on the isolated stack of compose.e2e.yaml with the reference dataset. The
// browser runs on a New York clock: the marketer picks a time on that clock, the screen names the zone, the server
// keeps the absolute time, nothing is sent before it, and the plan can be cancelled until then.

test.use({ timezoneId: 'America/New_York' });

const BRIEF =
    "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması " +
    'gönder. Samimi ama kısa olsun.';
const ZONE = 'America/New_York';

async function generate(page: Page): Promise<number> {
    await page.goto('/');
    await page.getByTestId('brief').fill(BRIEF);
    await page.getByTestId('generate').click();
    await page.waitForURL(/\/campaigns\/\d+$/u, { timeout: 30_000 });
    return Number(/\/campaigns\/(\d+)$/u.exec(page.url())?.[1]);
}

/** 10:00 on a New York calendar day two days from now, and the absolute time that is, computed here (not in the page). */
function tenOClockInNewYork(): { local: string; offset: string; utc: number } {
    const date = new Intl.DateTimeFormat('en-CA', {
        timeZone: ZONE,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(new Date(Date.now() + 2 * 86_400_000));
    const name =
        new Intl.DateTimeFormat('en-US', { timeZone: ZONE, timeZoneName: 'longOffset' })
            .formatToParts(new Date(`${date}T15:00:00Z`))
            .find((part) => part.type === 'timeZoneName')?.value ?? '';
    const offset = name.replace('GMT', '');
    return { local: `${date}T10:00`, offset: `UTC${offset}`, utc: Date.parse(`${date}T10:00:00${offset}`) };
}

async function json<T>(request: APIRequestContext, url: string): Promise<T> {
    const response = await request.get(url);
    expect(response.ok()).toBe(true);
    return ((await response.json()) as { data: T }).data;
}

type Delivery = {
    state: string;
    total: number;
    pending: number;
    channels: Record<'sms' | 'email', { sent: number; skipped: number; calls: number }>;
};

test('a time picked on a New York clock is kept as UTC, waits for its time and can be cancelled before it', async ({
    page,
    request,
}) => {
    const campaign = await generate(page);
    const at = tenOClockInNewYork();

    await page.getByTestId('send-later').check();
    await expect(page.getByTestId('send-at-zone')).toContainText(ZONE);
    await page.getByTestId('send-at').fill(at.local);
    // The chosen moment, on the user's clock, with the zone and its offset on that day.
    const summary = page.getByTestId('send-at-summary');
    await expect(summary).toContainText('10:00');
    await expect(summary).toContainText(`${ZONE} (${at.offset})`);
    await expect(page.getByTestId('approve')).toContainText('Onayla ve planla');

    await page.getByTestId('approve').click();

    await expect(page.getByTestId('approval-schedule')).toContainText(`${ZONE} (${at.offset})`);
    await page.getByTestId('approval-dialog-confirm').click();
    await page.waitForURL(new RegExp(`/campaigns/${campaign}/delivery$`, 'u'));

    // The server keeps the absolute time.
    const stored = await json<{ scheduled_for: string }>(request, `/api/campaigns/${campaign}`);
    expect(Date.parse(stored.scheduled_for)).toBe(at.utc);

    // The dashboard shows the plan on the same clock and keeps watching; nothing has been sent or even tried.
    const state = page.getByTestId('delivery-state');
    await expect(state).toHaveAttribute('data-state', 'scheduled');
    await expect(page.getByTestId('schedule-time')).toContainText('10:00');
    await expect(page.getByTestId('schedule-zone')).toHaveText(`${ZONE} (${at.offset})`);
    await expect(page.getByTestId('polling')).toHaveAttribute('data-active', 'true');
    let delivery = await json<Delivery>(request, `/api/campaigns/${campaign}/delivery`);
    expect([delivery.state, delivery.total, delivery.pending]).toEqual(['scheduled', 4, 4]);
    expect([delivery.channels.sms.calls, delivery.channels.email.calls]).toEqual([0, 0]);

    // Cancelled before its time: every message ends as skipped, none is ever sent.
    await page.getByTestId('cancel-schedule').click();
    await expect(page.getByTestId('cancel-dialog')).toBeVisible();
    await page.getByTestId('cancel-dialog-cancel').click();
    await expect(state).toHaveAttribute('data-state', 'scheduled');
    await page.getByTestId('cancel-schedule').click();
    await page.getByTestId('cancel-dialog-confirm').click();
    await expect(state).toHaveAttribute('data-state', 'cancelled');
    await expect(page.getByTestId('schedule-cancelled')).toContainText('hiçbir mesaj gönderilmedi');
    await expect(page.getByTestId('polling')).toHaveAttribute('data-active', 'false');
    delivery = await json<Delivery>(request, `/api/campaigns/${campaign}/delivery`);
    expect([delivery.state, delivery.pending]).toEqual(['cancelled', 0]);
    expect([delivery.channels.sms.skipped, delivery.channels.email.skipped]).toEqual([2, 2]);
    expect([delivery.channels.sms.calls, delivery.channels.email.calls]).toEqual([0, 0]);

    // The campaign screen says the same.
    await page.goto(`/campaigns/${campaign}`);
    await expect(page.getByTestId('approved-schedule')).toContainText('iptal edildi');
});

test('a time in the past is refused on screen before anything is sent to the server', async ({ page }) => {
    await generate(page);
    let approvals = 0;
    await page.route('**/api/campaigns/*/approval', async (route) => {
        approvals++;
        await route.continue();
    });

    await page.getByTestId('send-later').check();
    await page.getByTestId('send-at').fill('2020-01-01T09:00');

    await expect(page.getByTestId('send-at-error')).toContainText('en az 1 dakika ileride');
    await expect(page.getByTestId('approve')).toBeDisabled();

    // Back to "now": approving is possible again.
    await page.getByTestId('send-now').check();
    await expect(page.getByTestId('send-at-error')).toHaveCount(0);
    await expect(page.getByTestId('approve')).toBeEnabled();
    expect(approvals).toBe(0);
});

test('a schedule that expires while its confirmation is open cannot be submitted', async ({ page, request }) => {
    await page.clock.install();
    const id = await generate(page);
    const at = tenOClockInNewYork();
    let approvals = 0;
    page.on('request', (req) => {
        if (req.method() === 'POST' && req.url().endsWith(`/api/campaigns/${id}/approval`)) approvals++;
    });
    await page.getByTestId('send-later').check();
    await page.getByTestId('send-at').fill(at.local);
    await page.getByTestId('approve').click();
    await expect(page.getByTestId('approval-dialog-confirm')).toBeEnabled();
    await page.clock.fastForward(3 * 24 * 60 * 60 * 1000);
    await expect(page.getByTestId('approval-dialog')).toContainText('yeni bir zaman seçin');
    await expect(page.getByTestId('approval-dialog-confirm')).toBeDisabled();
    await page.getByTestId('approval-dialog-cancel').click();
    expect(approvals).toBe(0);
    expect((await json<{ status: string }>(request, `/api/campaigns/${id}`)).status).toBe('draft');
});

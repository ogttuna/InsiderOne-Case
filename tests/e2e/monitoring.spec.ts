import { expect, test, type APIRequestContext } from '@playwright/test';

// Watching delivery (DECISIONS.md §21, TK-7) on the isolated stack: the dashboard keeps the last known state through
// network errors and catches up once the network is back; the system page shows the 429s, the readiness check and
// the comparison with the provider's records.

const PROVIDER = process.env.E2E_PROVIDER_URL ?? 'http://mock-provider:8090';
const SAME_ORIGIN = { Origin: 'http://localhost:8000', 'Sec-Fetch-Site': 'same-origin' };
const BRIEF =
    "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması " +
    'gönder. Samimi ama kısa olsun.';

async function provider(request: APIRequestContext, settings: Record<string, number>): Promise<void> {
    expect((await request.put(`${PROVIDER}/_control`, { data: settings })).ok()).toBe(true);
}

/** A campaign generated from the example brief (fake Claude) and approved, through the API. */
async function approvedCampaign(request: APIRequestContext): Promise<number> {
    const generation = await request.post('/api/generations', { data: { brief: BRIEF }, headers: SAME_ORIGIN });
    const events = (await generation.text())
        .split('\n')
        .filter((line) => line.trim() !== '')
        .map((line) => JSON.parse(line) as { type: string; campaign?: { id: number } });
    expect(events.at(-1)?.type).toBe('done');
    const id = Number(events.at(-1)?.campaign?.id);

    const campaign = (await (await request.get(`/api/campaigns/${id}`)).json()) as {
        data: { audience: { version: string } };
    };
    const approval = await request.post(`/api/campaigns/${id}/approval`, {
        data: { revision: 1, audience_version: campaign.data.audience.version },
        headers: SAME_ORIGIN,
    });
    expect(approval.ok()).toBe(true);
    return id;
}

test.afterEach(async ({ request }) => {
    await provider(request, { rate_limited_rate: 0, retry_after_seconds: 1 });
});

test('the dashboard rides out network errors, then the system page shows the 429s and a clean comparison', async ({
    page,
    request,
}) => {
    // Every call gets a 429 for now, so the delivery stays open while the network fails.
    await provider(request, { rate_limited_rate: 1, retry_after_seconds: 2 });
    const id = await approvedCampaign(request);

    await page.goto(`/campaigns/${id}/delivery`);
    const state = page.getByTestId('delivery-state');
    await expect(state).toHaveAttribute('data-state', 'sending');
    await expect(page.getByTestId('polling')).toHaveAttribute('data-active', 'true');

    // The network fails: the last known state stays on screen, the problem is shown, and polling goes on.
    await page.route('**/api/campaigns/*/delivery', (route) => route.abort('internetdisconnected'));
    await expect(page.getByTestId('poll-error')).toContainText('Sunucuya ulaşılamadı', { timeout: 10_000 });
    await expect(page.getByTestId('poll-error')).toContainText('yeniden denenecek');
    await expect(state).toHaveAttribute('data-state', 'sending');
    await expect(page.getByTestId('polling')).toHaveAttribute('data-active', 'true');

    // The network and the provider recover: the screen catches up by itself and stops once delivery is done.
    await provider(request, { rate_limited_rate: 0 });
    await page.unroute('**/api/campaigns/*/delivery');
    await expect(state).toHaveAttribute('data-state', 'done', { timeout: 60_000 });
    await expect(page.getByTestId('poll-error')).toHaveCount(0);
    await expect(page.getByTestId('polling')).toHaveAttribute('data-active', 'false');
    await expect(page.getByTestId('channel-sms')).toHaveAttribute('data-sent', '2');
    await expect(page.getByTestId('channel-email')).toHaveAttribute('data-sent', '2');
    expect(
        Number(await page.locator('[data-testid="channel-sms"] [data-count="rate_limited"]').innerText()),
    ).toBeGreaterThan(0);

    // Once done, the campaign is compared with what the provider holds: everything agrees.
    await expect(page.getByTestId('reconciliation')).toHaveAttribute('data-mismatches', '0');

    // The system page: ready, the 429s counted, no differences from the provider's records.
    await page.getByTestId('nav-system').click();
    await expect(page).toHaveURL('/system');
    await expect(page.getByTestId('system-health')).toHaveAttribute('data-status', 'ok');
    await expect(page.getByTestId('check-database')).toHaveAttribute('data-status', 'ok');
    expect(Number(await page.getByTestId('system-channel-sms').getAttribute('data-rate-limited'))).toBeGreaterThan(0);
    await expect(page.getByTestId('system-reconciliation')).toHaveAttribute('data-mismatches', '0');
    await expect(page.getByTestId('system-queue')).toHaveAttribute('data-looping', '0');
});

test('the system page never shows an old healthy state as current, and health does not wait for metrics', async ({
    page,
}) => {
    await page.goto('/system');
    const banner = page.getByTestId('system-health');
    await expect(banner).toHaveAttribute('data-status', 'ok');

    // The metrics stop answering while the readiness check reports the database down: the banner turns red on its
    // own schedule, the metrics are marked as not current once their limit has passed.
    await page.route('**/api/metrics', () => {});
    await page.route('**/api/health', (route) =>
        route.fulfill({
            status: 503,
            contentType: 'application/json',
            body: JSON.stringify({
                status: 'unhealthy',
                checked_at: new Date().toISOString(),
                checks: {
                    database: { status: 'fail', message: 'Veritabanı 3 sn içinde yanıt vermedi.' },
                    queue: { status: 'unknown', message: 'Veritabanı olmadan kontrol edilemedi.' },
                    delivery: { status: 'unknown', message: 'Veritabanı olmadan kontrol edilemedi.' },
                },
            }),
        }),
    );
    await expect(banner).toHaveAttribute('data-status', 'unhealthy', { timeout: 7_000 });
    await expect(page.getByTestId('check-database')).toContainText('3 sn içinde yanıt vermedi');
    await expect(page.getByTestId('system-metrics-error')).toContainText('Metrikler güncel değil', {
        timeout: 20_000,
    });
    await expect(page.getByTestId('system-metrics-error')).toContainText('10 sn içinde gelmedi');

    // The readiness check stops answering too: the last answer is no longer shown as the current state.
    await page.unroute('**/api/health');
    await page.route('**/api/health', () => {});
    await expect(banner).toHaveAttribute('data-status', 'unknown', { timeout: 25_000 });
    await expect(banner).toContainText('Güncel duruma ulaşılamadı');
    await expect(banner).toContainText('8 sn içinde yanıt vermedi');
    await expect(page.getByTestId('health-last-known')).toContainText('Sistem sağlıksız');
    await expect(page.getByTestId('check-database')).toHaveCount(0);

    // Both answer again: one click brings the current state back.
    await page.unrouteAll({ behavior: 'ignoreErrors' });
    await banner.getByRole('button', { name: 'Şimdi dene' }).click();
    await expect(banner).toHaveAttribute('data-status', 'ok', { timeout: 10_000 });
    await expect(page.getByTestId('system-metrics-error')).toHaveCount(0, { timeout: 10_000 });
});

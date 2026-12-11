import { expect, test, type Page, type Route } from '@playwright/test';

// An approval whose answer does not arrive whole (DECISIONS.md §17): while its outcome is unknown the screen shows
// neither success nor refusal, and it asks the server instead of guessing. On the isolated stack of
// compose.e2e.yaml with the reference dataset.

const BRIEF =
    "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması " +
    'gönder. Samimi ama kısa olsun.';
const SAME_ORIGIN = { Origin: 'http://localhost:8000', 'Sec-Fetch-Site': 'same-origin' };

async function generate(page: Page): Promise<number> {
    await page.goto('/');
    await page.getByTestId('brief').fill(BRIEF);
    await page.getByTestId('generate').click();
    await page.waitForURL(/\/campaigns\/\d+$/u, { timeout: 30_000 });
    return Number(/\/campaigns\/(\d+)$/u.exec(page.url())?.[1]);
}

const isCheck = (campaign: number) => (response: { url(): string; request(): { method(): string } }) =>
    response.url().endsWith(`/api/campaigns/${campaign}`) && response.request().method() === 'GET';

test('a 200 whose body broke off is not taken for the answer: the screen asks the server', async ({ page }) => {
    const campaign = await generate(page);
    let approvals = 0;
    await page.route(`**/api/campaigns/${campaign}/approval`, async (route: Route) => {
        approvals++;
        const response = await route.fetch();
        const body = await response.text();
        await route.fulfill({ status: 200, contentType: 'application/json', body: body.slice(0, body.length / 2) });
    });

    await page.getByTestId('approve').click();

    await page.getByTestId('approval-dialog-confirm').click();

    await page.waitForURL(new RegExp(`/campaigns/${campaign}/delivery$`, 'u'));
    expect(approvals).toBe(1);
});

test('a check that comes back before the approval was processed shows neither success nor refusal', async ({
    page,
    request,
}) => {
    const campaign = await generate(page);
    // The approval is held on its way to the server, and the screen loses the connection.
    let held: unknown = null;
    await page.route(`**/api/campaigns/${campaign}/approval`, async (route: Route) => {
        held = route.request().postDataJSON();
        await route.abort('connectionreset');
    });
    const firstCheck = page.waitForResponse(isCheck(campaign));

    await page.getByTestId('approve').click();

    await page.getByTestId('approval-dialog-confirm').click();
    await firstCheck;

    // The server still has a draft: that is not a refusal, the approval may still be on its way.
    const notice = page.getByTestId('notice');
    await expect(notice).toHaveAttribute('data-kind', 'info');
    await expect(notice).toContainText('sonucu');
    await expect(notice).not.toContainText('Onay verilmedi');
    await expect(page.getByTestId('approve')).toBeDisabled();

    // Now it arrives and goes through; the screen's next check finds the campaign approved.
    const late = await request.post(`/api/campaigns/${campaign}/approval`, { data: held, headers: SAME_ORIGIN });
    expect(late.status()).toBe(200);
    await page.waitForURL(new RegExp(`/campaigns/${campaign}/delivery$`, 'u'), { timeout: 15_000 });
});

test('an approval still unknown after the checks stays unknown; approving again is safe', async ({ page, request }) => {
    const campaign = await generate(page);
    let held: unknown = null;
    let approvals = 0;
    await page.route(`**/api/campaigns/${campaign}/approval`, async (route: Route) => {
        approvals++;
        if (approvals === 1) {
            held = route.request().postDataJSON();
            await route.abort('connectionreset');
        } else {
            await route.continue();
        }
    });

    await page.getByTestId('approve').click();

    await page.getByTestId('approval-dialog-confirm').click();

    // Nothing is known after the checks: still no verdict, and approval can be asked for again.
    const notice = page.getByTestId('notice');
    await expect(notice).toContainText('belli değil', { timeout: 20_000 });
    await expect(notice).toHaveAttribute('data-kind', 'info');
    await expect(page.getByTestId('approve')).toBeEnabled();

    // The first request arrives after all; then the marketer approves again. The campaign is approved once, and
    // the second answer ("already approved") is recognised as the first approval's outcome.
    expect(
        (await request.post(`/api/campaigns/${campaign}/approval`, { data: held, headers: SAME_ORIGIN })).status(),
    ).toBe(200);
    await page.getByTestId('approve').click();
    await page.getByTestId('approval-dialog-confirm').click();
    await page.waitForURL(new RegExp(`/campaigns/${campaign}/delivery$`, 'u'));
    expect(approvals).toBe(2);
});

test('leaving while the approval answer is on its way keeps the user where they went; delivery goes on', async ({
    page,
    request,
}) => {
    const campaign = await generate(page);
    // The server approves at once; its answer reaches the screen only once the user has gone elsewhere.
    let release!: () => void;
    const released = new Promise<void>((resolve) => (release = resolve));
    let answered = false;
    await page.route(`**/api/campaigns/${campaign}/approval`, async (route: Route) => {
        const response = await route.fetch();
        await released;
        await route.fulfill({ response });
        answered = true;
    });

    await page.getByTestId('approve').click();

    await page.getByTestId('approval-dialog-confirm').click();
    await expect
        .poll(async () => ((await (await request.get(`/api/campaigns/${campaign}`)).json()) as Campaign).data.status)
        .toBe('approved');
    await page.getByTestId('nav-system').click();
    await expect(page).toHaveURL('/system');

    release();
    await expect.poll(() => answered).toBe(true);
    // Time for a late navigation to happen, if it were going to.
    await page.waitForTimeout(2_000);
    await expect(page).toHaveURL('/system');
    await expect(page.getByTestId('system-health')).toBeVisible();

    // The approval stands and its delivery runs to the end without the screen.
    await expect
        .poll(
            async () =>
                ((await (await request.get(`/api/campaigns/${campaign}/delivery`)).json()) as Delivery).data.state,
            { timeout: 60_000 },
        )
        .toBe('done');
    const delivery = ((await (await request.get(`/api/campaigns/${campaign}/delivery`)).json()) as Delivery).data;
    expect([delivery.channels.sms.sent, delivery.channels.email.sent]).toEqual([2, 2]);
});

type Campaign = { data: { status: string } };
type Delivery = { data: { state: string; channels: Record<'sms' | 'email', { sent: number }> } };

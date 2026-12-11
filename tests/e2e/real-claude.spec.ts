import { readFileSync, writeFileSync } from 'node:fs';
import { expect, test, type Page } from '@playwright/test';

// L01 of the live Claude evaluation (tests/Experiments/LiveEval/live-eval.json) in a browser: an A/B campaign is
// generated, variant B's English SMS is edited and saved, and the campaign is approved and delivered to the mock
// provider. With the real API it costs money, so it runs only from tests/Experiments/claude-real.sh, which reserves
// its cost first, keeps what this test measured, and then judges the texts and what the provider received
// (LiveEval.php). This test only drives the screen and fails if the flow breaks. `make e2e` skips it.

const MODE = process.env.E2E_CLAUDE_TRIAL ?? '';
const RECORDS = process.env.E2E_RECORDS ?? '';
const RUN = process.env.E2E_LIVE_RUN ?? 'L01';

interface Expectations {
    scenarios: Record<string, { brief: string; reachable?: { sms: number; email: number } }>;
    runs: { id: string; scenario: string }[];
    browser: { edit_b_en_sms: string };
}

const data = JSON.parse(readFileSync('tests/Experiments/LiveEval/live-eval.json', 'utf8')) as Expectations;
const scenario = data.scenarios[data.runs.find((run) => run.id === RUN)?.scenario ?? 'L01'];
// The fake rehearsal uses a brief within the mock grammar, with the same audience rule.
const BRIEF = process.env.E2E_LIVE_BRIEF || (scenario?.brief ?? '');
const EDIT = data.browser.edit_b_en_sms;

// The initial answer plus at most two corrections. Both stages share those two corrections; these waits are
// conservative per stage. The content deadline may overrun by one read timeout (30 s, DECISIONS.md §20).
const AUDIENCE_WAIT_MS = 3 * 65_000;
const DRAFTS_WAIT_MS = 3 * (60_000 + 180_000 + 30_000 + 10_000);
const DELIVERY_WAIT_MS = 120_000;

test.skip(MODE === '', 'calls the real Claude API: only tests/Experiments/claude-real.sh');
test.setTimeout(AUDIENCE_WAIT_MS + DRAFTS_WAIT_MS + DELIVERY_WAIT_MS + 60_000);

const record: Record<string, unknown> = { run: RUN, mode: MODE };
const keep = () => {
    if (RECORDS !== '') writeFileSync(`${RECORDS}/${RUN}-screen.json`, JSON.stringify(record, null, 2));
};

// A failed run keeps what the screen showed.
test.afterEach(async ({ page }, testInfo) => {
    if (RECORDS === '' || testInfo.status === testInfo.expectedStatus) return;
    await page.screenshot({ path: `${RECORDS}/${RUN}-failure.png`, fullPage: true }).catch(() => undefined);
    record.failure = testInfo.error?.message;
    record.screenError = await page
        .getByTestId('generation-error')
        .textContent({ timeout: 1_000 })
        .catch(() => null);
    keep();
});

/** Every variant and language as the campaign page shows them. */
async function shownTexts(page: Page): Promise<Record<string, { sms: string; subject: string; body: string }>> {
    const texts: Record<string, { sms: string; subject: string; body: string }> = {};
    for (const variant of ['a', 'b']) {
        await page.getByTestId(`variant-tab-${variant}`).click();
        for (const language of ['tr', 'en']) {
            await page.getByTestId(`language-tab-${language}`).click();
            texts[`${variant}/${language}`] = {
                sms: await page.getByTestId('edit-sms').inputValue(),
                subject: await page.getByTestId('edit-subject').inputValue(),
                body: await page.getByTestId('edit-body').inputValue(),
            };
        }
    }
    return texts;
}

test('live L01: an A/B campaign is generated, its English B SMS edited, approved and delivered', async ({ page }) => {
    await page.goto('/');
    await expect(page.getByTestId('claude-mode')).toHaveAttribute('data-mode', MODE);

    await page.getByTestId('brief').fill(BRIEF);
    await page.getByTestId('ab-test').check();
    const started = Date.now();
    const streamRecord = page
        .waitForResponse(
            (response) =>
                new URL(response.url()).pathname === '/api/generations' && response.request().method() === 'POST',
            { timeout: AUDIENCE_WAIT_MS + DRAFTS_WAIT_MS },
        )
        .then(async (response) => {
            const events = (await response.text())
                .split('\n')
                .filter((line) => line.trim() !== '')
                .map((line) => JSON.parse(line) as { type?: string; repairs?: number });
            const terminal = events.findLast((event) => event.type === 'done' || event.type === 'error');
            if (Number.isInteger(terminal?.repairs)) {
                record.repairs = terminal?.repairs;
                keep();
            }
        })
        // Missing evidence is kept as unknown. The budget then charges the full reservation and stops.
        .catch(() => undefined);
    await page.getByTestId('generate').click();

    // The audience first. Once it is shown, the content call follows: the budget expects it in the call log.
    await expect(page.getByTestId('audience')).toBeVisible({ timeout: AUDIENCE_WAIT_MS });
    record.audienceShown = true;
    keep();
    // The counts written by hand in live-eval.json.
    await expect(page.getByTestId('count-SMS')).toHaveText(String(scenario?.reachable?.sms), {
        timeout: AUDIENCE_WAIT_MS,
    });
    await expect(page.getByTestId('count-E-posta')).toHaveText(String(scenario?.reachable?.email));
    record.audienceMs = Date.now() - started;

    // Text on the screen while the answer is still being written: before `done`, the page is still the generation.
    await expect(page.getByTestId('sms-text')).not.toBeEmpty({ timeout: DRAFTS_WAIT_MS });
    record.firstTextMs = Date.now() - started;
    record.statusWhileText = (await page.getByTestId('generation-status').textContent())?.trim();
    record.urlWhileText = new URL(page.url()).pathname;
    if (RECORDS !== '') await page.screenshot({ path: `${RECORDS}/${RUN}-streaming.png`, fullPage: true });

    // A finished, checked answer opens as a saved campaign; an error ends the run at once.
    const error = page.getByTestId('generation-error');
    const outcome = async (): Promise<string> =>
        /\/campaigns\/\d+$/u.test(page.url()) ? 'saved' : (await error.isVisible()) ? 'error' : 'waiting';
    await expect.poll(outcome, { timeout: DRAFTS_WAIT_MS }).not.toBe('waiting');
    await streamRecord;
    record.doneMs = Date.now() - started;
    if ((await outcome()) === 'error') {
        record.error = (await error.textContent())?.trim();
        keep();
        throw new Error(`generation failed: ${String(record.error)}`);
    }
    record.campaignId = Number(/\/campaigns\/(\d+)$/u.exec(page.url())?.[1]);
    if (RECORDS !== '') await page.screenshot({ path: `${RECORDS}/${RUN}-campaign.png`, fullPage: true });
    record.generated = await shownTexts(page);
    keep();
    expect(record.statusWhileText).toMatch(/^İçerik (yazılıyor…|düzeltiliyor \([12]\/2\)…)$/u);
    expect(record.urlWhileText).toBe('/');

    // Edit variant B's English SMS only, and save it as revision 2.
    await page.getByTestId('variant-tab-b').click();
    await page.getByTestId('language-tab-en').click();
    await page.getByTestId('edit-sms').fill(EDIT);
    await page.getByTestId('save').click();
    await expect(page.getByTestId('notice')).toContainText('Revizyon 2 kaydedildi');
    record.saved = await shownTexts(page);
    keep();

    // Approve and follow the delivery to its end.
    await expect(page.getByTestId('approve')).toBeEnabled();
    await page.getByTestId('approve').click();
    await page.getByTestId('approval-dialog-confirm').click();
    await page.waitForURL(/\/campaigns\/\d+\/delivery$/u);
    await expect(page.getByTestId('delivery-state')).toHaveAttribute('data-state', 'done', {
        timeout: DELIVERY_WAIT_MS,
    });
    record.deliveredMs = Date.now() - started;
    if (RECORDS !== '') await page.screenshot({ path: `${RECORDS}/${RUN}-delivery.png`, fullPage: true });
    keep();
});

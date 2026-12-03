import { writeFileSync } from 'node:fs';
import { expect, test } from '@playwright/test';

// The example brief with the real Claude API on the screen (PLAN Stage 9). It costs money, so it runs only from
// tests/Experiments/claude-real.sh, which starts the isolated stack in real mode with the user's key and keeps what
// this test measured (or in fake mode, for a free rehearsal). `make e2e` skips it and never calls the real API.

const MODE = process.env.E2E_CLAUDE_TRIAL ?? '';
const RECORDS = process.env.E2E_RECORDS ?? '';
const BRIEF =
    "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması " +
    'gönder. Samimi ama kısa olsun.';

// The app's own limits (DECISIONS.md §20): 60 s for each call to start, 180 s for the drafts once started.
const AUDIENCE_WAIT_MS = 65_000;
const DRAFTS_WAIT_MS = 60_000 + 180_000 + 10_000;

test.skip(MODE === '', 'calls the real Claude API: only tests/Experiments/claude-real.sh');
test.setTimeout(AUDIENCE_WAIT_MS + DRAFTS_WAIT_MS + 30_000);

// A failed trial keeps what the screen showed.
test.afterEach(async ({ page }, testInfo) => {
    if (RECORDS === '' || testInfo.status === testInfo.expectedStatus) return;
    await page.screenshot({ path: `${RECORDS}/failure.png`, fullPage: true }).catch(() => undefined);
    const error = await page
        .getByTestId('generation-error')
        .textContent({ timeout: 1_000 })
        .catch(() => null);
    writeFileSync(`${RECORDS}/failure.json`, JSON.stringify({ error: testInfo.error?.message, screenError: error }, null, 2));
});

test('real Claude: the audience is shown first, then the drafts stream onto the screen and are saved', async ({
    page,
}) => {
    await page.goto('/');
    await expect(page.getByTestId('claude-mode')).toHaveAttribute('data-mode', MODE);

    await page.getByTestId('brief').fill(BRIEF);
    const started = Date.now();
    await page.getByTestId('generate').click();

    // The reference dataset: K1 Ayşe and K2 Mehmet by SMS, K1 and K3 Zeynep by email (KT-1, KT-4).
    await expect(page.getByTestId('count-SMS')).toHaveText('2', { timeout: AUDIENCE_WAIT_MS });
    await expect(page.getByTestId('count-E-posta')).toHaveText('2');
    const audienceMs = Date.now() - started;
    const audience = await page.getByTestId('audience').getByRole('listitem').allTextContents();

    // Text on the screen while the answer is still being written.
    await expect(page.getByTestId('sms-text')).not.toBeEmpty({ timeout: DRAFTS_WAIT_MS });
    const firstTextMs = Date.now() - started;
    const writing = (await page.getByTestId('generation-status').textContent())?.trim();
    if (RECORDS !== '') await page.screenshot({ path: `${RECORDS}/streaming.png`, fullPage: true });

    // A finished, checked draft opens as a saved campaign; an error ends the trial at once.
    const error = page.getByTestId('generation-error');
    const outcome = async (): Promise<string> =>
        /\/campaigns\/\d+$/u.test(page.url()) ? 'saved' : (await error.isVisible()) ? 'error' : 'waiting';
    await expect.poll(outcome, { timeout: DRAFTS_WAIT_MS }).not.toBe('waiting');
    if ((await outcome()) === 'error') throw new Error(`generation failed: ${(await error.textContent())?.trim()}`);
    const doneMs = Date.now() - started;
    if (RECORDS !== '') await page.screenshot({ path: `${RECORDS}/campaign.png`, fullPage: true });

    // The saved drafts, as the campaign page shows them.
    const draft = {
        sms: await page.getByTestId('edit-sms').inputValue(),
        subject: await page.getByTestId('edit-subject').inputValue(),
        body: await page.getByTestId('edit-body').inputValue(),
    };
    const record = { audienceMs, firstTextMs, doneMs, statusWhileText: writing, audience, draft };
    console.log(`real Claude on screen: ${JSON.stringify(record)}`);
    if (RECORDS !== '') writeFileSync(`${RECORDS}/screen.json`, JSON.stringify(record, null, 2));
    expect(writing).toBe('İçerik yazılıyor…');
    // The brief's offer: a 30% discount, in the SMS and in the email.
    expect(draft.sms).toMatch(/%\s?30|yüzde\s?30/iu);
    expect(`${draft.subject} ${draft.body}`).toMatch(/%\s?30|yüzde\s?30/iu);
});

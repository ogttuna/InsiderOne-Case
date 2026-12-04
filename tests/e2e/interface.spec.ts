import { expect, test, type APIRequestContext } from '@playwright/test';

// Screen behaviour of Stage 13 on the isolated stack: unsaved edits are not lost by leaving (TK-4), and an address
// that names no campaign says so instead of loading forever (TK-5, TK-8). Turkish letters are drawn with the
// interface's own font (DECISIONS.md §22).

const SAME_ORIGIN = { Origin: 'http://localhost:8000', 'Sec-Fetch-Site': 'same-origin' };
const BRIEF = 'Son 7 günde alışveriş yapan kullanıcılara teşekkür mesajı gönder.';

async function draftCampaign(request: APIRequestContext): Promise<number> {
    const response = await request.post('/api/generations', { data: { brief: BRIEF }, headers: SAME_ORIGIN });
    const events = (await response.text())
        .split('\n')
        .filter((line) => line.trim() !== '')
        .map((line) => JSON.parse(line) as { type: string; campaign?: { id: number } });
    expect(events.at(-1)?.type).toBe('done');
    return Number(events.at(-1)?.campaign?.id);
}

test('leaving a campaign with unsaved edits asks first; staying keeps the edits', async ({ page, request }) => {
    const id = await draftCampaign(request);
    await page.goto(`/campaigns/${id}`);
    await page.getByTestId('edit-sms').fill('Kaydedilmemiş bir deneme metni');
    await expect(page.getByTestId('dirty-state')).toHaveAttribute('data-dirty', 'true');

    // Cancel: the page and the edit stay.
    let asked = '';
    page.once('dialog', (dialog) => {
        asked = dialog.message();
        void dialog.dismiss();
    });
    await page.getByTestId('nav-system').click();
    await expect(page).toHaveURL(`/campaigns/${id}`);
    expect(asked).toContain('Kaydedilmemiş değişiklikler var');
    await expect(page.getByTestId('edit-sms')).toHaveValue('Kaydedilmemiş bir deneme metni');

    // Confirm: the user leaves; nothing was saved.
    page.once('dialog', (dialog) => void dialog.accept());
    await page.getByTestId('nav-system').click();
    await expect(page).toHaveURL('/system');
    const saved = (await (await request.get(`/api/campaigns/${id}`)).json()) as {
        data: { revision: { number: number } };
    };
    expect(saved.data.revision.number).toBe(1);
});

test('an unknown campaign address says so instead of loading forever', async ({ page }) => {
    await page.goto('/campaigns/999999');
    await expect(page.getByTestId('load-error')).toContainText('Kampanya bulunamadı');
    await page.goto('/campaigns/999999/delivery');
    await expect(page.getByTestId('load-error')).toContainText('Kampanya bulunamadı');
});

test('Turkish letters are drawn with the interface font, none with a fallback font', async ({ page }) => {
    await page.goto('/');
    // Every Turkish letter, in the two weights most text uses, inheriting the page's font like any other text.
    await page.evaluate(() => {
        for (const [id, weight] of [
            ['letters-regular', '400'],
            ['letters-semibold', '600'],
        ]) {
            const line = document.createElement('p');
            line.id = id;
            line.style.fontWeight = weight;
            line.textContent = 'Çç Ğğ İı Öö Şş Üü';
            document.body.append(line);
        }
    });

    // Chromium names the fonts it actually drew a node's text with; a letter missing from the font would add another.
    const cdp = await page.context().newCDPSession(page);
    await cdp.send('DOM.enable');
    await cdp.send('CSS.enable');
    const { root } = await cdp.send('DOM.getDocument');
    const drawnWith = async (selector: string): Promise<string[]> => {
        const { nodeId } = await cdp.send('DOM.querySelector', { nodeId: root.nodeId, selector });
        const { fonts } = await cdp.send('CSS.getPlatformFontsForNode', { nodeId });
        return fonts.map((font) => (font.isCustomFont ? font.familyName : `${font.familyName} (system)`));
    };
    for (const selector of ['#letters-regular', '#letters-semibold']) {
        await expect.poll(() => drawnWith(selector)).toEqual([expect.stringMatching(/^IBM Plex Sans/u)]);
    }
});

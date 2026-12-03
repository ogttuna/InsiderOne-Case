import { expect, test, type APIRequestContext } from '@playwright/test';

// Screen behaviour of Stage 13 on the isolated stack: unsaved edits are not lost by leaving (TK-4), and an address
// that names no campaign says so instead of loading forever (TK-5, TK-8).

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
    await expect(page.getByTestId('load-error')).toContainText('Böyle bir kampanya yok');
    await page.goto('/campaigns/999999/delivery');
    await expect(page.getByTestId('load-error')).toContainText('Kampanya bulunamadı');
});

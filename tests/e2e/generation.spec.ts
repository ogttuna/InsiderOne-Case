import { expect, test } from '@playwright/test';

// The generation screen with the fake Claude service (DECISIONS.md §15, §20), on the isolated stack: the screen
// says which model is in use, and a brief that needs changes stops before any audience or draft, naming every
// unsupported or unclear part so the marketer can edit the brief.

test('the screen says the fake Claude service is in use', async ({ page }) => {
    await page.goto('/');

    await expect(page.getByTestId('claude-mode')).toHaveAttribute('data-mode', 'fake');
    await expect(page.getByTestId('claude-mode')).toContainText('Mock');
});

test('an unsupported or unclear brief is shown with what to change, and nothing is generated', async ({ page }) => {
    await page.goto('/');

    await page.getByTestId('brief').fill("İstanbul'da yaşayan 30 yaş üstü kullanıcılara yeni sezon indirimini duyur.");
    await page.getByTestId('generate').click();
    await expect(page.getByTestId('generation-error')).toHaveAttribute('data-code', 'needs_changes');
    await expect(page.getByTestId('unsupported')).toContainText('30 yaş üstü');

    await page.getByTestId('brief').fill('Sadık müşterilere bir şeyler gönder.');
    await page.getByTestId('generate').click();
    await expect(page.getByTestId('unclear').getByRole('listitem')).toHaveText([/Kitle belirsiz/u, /Teklif belirsiz/u]);
    await expect(page.getByTestId('generation-error')).toHaveAttribute('data-code', 'needs_changes');

    await expect(page.getByTestId('audience')).toHaveCount(0);
    await expect(page.getByTestId('draft')).toHaveCount(0);
    expect(page.url()).not.toMatch(/\/campaigns\//u);
});

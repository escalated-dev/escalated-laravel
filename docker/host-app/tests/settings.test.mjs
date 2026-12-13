import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import test from 'node:test';
import { chromium } from 'playwright-core';

test('the demo opens named ticket and settings routes and persists an edit', async () => {
    const origin = `http://localhost:${process.env.APP_PORT || 8000}`;
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage();
        await page.goto(`${origin}/demo`);
        await page.getByRole('button', { name: /Alice Admin/ }).click();
        await page.waitForURL('**/support/admin/tickets');
        await page.locator('a[href*="/support/admin/tickets/"]').filter({ hasText: /ESC-/ }).first().waitFor();

        await page.goto(`${origin}/support/admin/settings`);
        await page.getByTestId('esc-settings-ai-link').click();
        await page.waitForURL('**/support/admin/settings/ai');

        const instructions = page.getByTestId('esc-ai-instructions');
        const original = await instructions.inputValue();
        async function saveAndReload(value) {
            await instructions.fill(value);
            const submitted = page.waitForResponse(response =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname === '/support/admin/settings/ai'
            );
            await page.getByTestId('esc-ai-save').click();
            assert.ok([302, 303].includes((await submitted).status()));
            await page.reload();
            assert.equal(await instructions.inputValue(), value);
        }
        await saveAndReload(`Browser check ${randomUUID()}`);
        await saveAndReload(original);
    } finally {
        await browser.close();
    }
});

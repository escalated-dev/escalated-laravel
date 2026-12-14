import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { spawnSync } from 'node:child_process';
import { resolve } from 'node:path';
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
            const saved = await submitted;
            assert.ok([302, 303].includes(saved.status()));
            await page.reload();
            assert.equal(await instructions.inputValue(), value);
            return saved.request().headers()['x-inertia-version'];
        }
        await saveAndReload(`Browser check ${randomUUID()}`);
        const version = await saveAndReload(original);

        const suite = process.env.ESCALATED_CONFORMANCE_DIR;
        if (suite) {
            const cookies = await page.context().cookies(origin);
            const session = cookies.map(cookie => cookie.name + '=' + cookie.value).join('; ');
            assert.ok(session, 'Expected a signed-in demo session');
            const check = spawnSync(process.execPath, [
                'node_modules/vitest/vitest.mjs', 'run', '--config', 'vitest.ui.config.ts',
            ], {
                cwd: suite,
                stdio: 'inherit',
                env: {
                    ...process.env,
                    ESCALATED_CONFORMANCE_INERTIA_VERSION: version || '',
                    ESCALATED_CONFORMANCE_WEB_SESSION: session,
                    ESCALATED_CONFORMANCE_PAGES: resolve('node_modules/@escalated-dev/escalated/pages.json'),
                },
            });
            if (check.error) throw check.error;
            assert.equal(check.status, 0, 'Shared frontend page checks failed');
        }
    } finally {
        await browser.close();
    }
});

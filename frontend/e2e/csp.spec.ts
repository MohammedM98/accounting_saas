/// <reference lib="dom" />
import { readFileSync } from 'node:fs';
import { expect, test, type Page } from '@playwright/test';

// SB-10, PK-00-P5-01: the built app runs under the policy the web server sends. The policy is read
// from the stack's nginx.conf (the same five headers as staging and the API, HeadersTest) and put on
// every page the preview server answers, so Chromium enforces it as it would behind nginx. Radix
// Select and ScrollArea, the scroll lock of every Radix modal and react-aria write <style> elements;
// the policy must let them through, or a select scrolls the page behind it.

const POLICY = /add_header Content-Security-Policy "([^"]+)" always;/.exec(
  readFileSync(new URL('../../deploy/compose/nginx.conf', import.meta.url), 'utf8'),
)?.[1];

async function underPolicy(page: Page) {
  expect(POLICY, 'deploy/compose/nginx.conf sends a Content-Security-Policy').toBeTruthy();
  await page.route('**/*', async (route) => {
    if (!route.request().isNavigationRequest()) return route.continue();
    const response = await route.fetch();
    await route.fulfill({ response, headers: { ...response.headers(), 'content-security-policy': POLICY! } });
  });
  // Every refusal of the page, script or style, collected before any of its own scripts runs.
  await page.addInitScript(() => {
    const refused: string[] = [];
    (window as unknown as { refused: string[] }).refused = refused;
    document.addEventListener('securitypolicyviolation', (e) => refused.push(`${e.effectiveDirective} ${e.blockedURI}`));
  });
}

const refused = (page: Page) => page.evaluate(() => (window as unknown as { refused: string[] }).refused);

test.beforeEach(async ({ page }) => underPolicy(page));

test('SB-10 the pages run under the policy and nothing is refused', async ({ page }) => {
  // /dev/components last: it starts the MSW worker, and a page the worker serves skips page.route.
  for (const path of ['/dev/ui', '/dev/foundations/list', '/dev/foundations/document-form', '/dev/foundations/settings', '/dev/components']) {
    const response = await page.goto(path);
    expect(response?.headers()['content-security-policy'], path).toBe(POLICY);
    await expect(page.locator('h1').first()).toBeVisible();
    // Opening a select mounts its viewport style and the scroll lock's.
    const select = page.locator('[role=combobox]:not([disabled])').first();
    if (await select.isVisible()) {
      await select.click();
      await expect(page.getByRole('listbox')).toBeVisible();
      await page.keyboard.press('Escape');
    }
    expect(await refused(page), path).toEqual([]);
  }
});

test('SB-10 an open select locks the page behind it under the policy', async ({ page }) => {
  await page.goto('/dev/ui');
  await page.getByRole('combobox').first().click();
  await expect(page.getByRole('listbox')).toBeVisible();

  expect(await page.evaluate(() => getComputedStyle(document.body).overflow)).toBe('hidden');
});

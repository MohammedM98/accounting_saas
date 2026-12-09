/// <reference lib="dom" />
import { expect, test, type Page } from '@playwright/test';
import { resetBackend } from './support/backend';
import { emailOf, field, newFiscalYear, register } from './support/page';

// UX-FX-02: an open dialog covers the whole page behind it, on the desktop and the phone: the top bar,
// the sidebar and the phone's sticky save bar of a form page sit under its overlay, which takes every
// tap. Checked with the browser's own hit test (jsdom has no stacking), on the leave guard of S2-02 and
// S1-09 and on S2-04's lock confirm. Each test registers its own company.

test.beforeAll(() => resetBackend());

type Box = { x: number; y: number; width: number; height: number };

/**
 * Nothing of the app is drawn above the dialog's overlay, nor answers a tap: at every point of a grid
 * over the screen, and at the centre of each box given (the buttons the dialog must cover, which must be
 * on the screen), the element hit is outside #root, in the dialog's portal. A Radix modal turns the
 * pointer off on <body>, which hides the app from the hit test however it is stacked, so the stacking is
 * read with the pointer turned back on, then the taps with the page as the dialog left it. The hit test
 * cannot see an element the app itself draws with the pointer off.
 */
async function expectCovered(page: Page, boxes: Box[]) {
  const reached = await page.evaluate((centres) => {
    const points = [...centres];
    for (let i = 0; i <= 8; i++) for (let j = 0; j <= 4; j++) points.push({ x: ((innerWidth - 2) * j) / 4 + 1, y: ((innerHeight - 2) * i) / 8 + 1 });
    const off = centres.filter(({ x, y }) => x < 0 || y < 0 || x > innerWidth || y > innerHeight).map(({ x, y }) => `${Math.round(x)},${Math.round(y)}: off the screen`);
    const above = () =>
      points
        .filter(({ x, y }) => document.getElementById('root')?.contains(document.elementFromPoint(x, y)))
        .map(({ x, y }) => `${Math.round(x)},${Math.round(y)}: ${document.elementFromPoint(x, y)?.textContent?.trim().slice(0, 30) ?? ''}`);
    const tapped = above();
    // Through the CSSOM, which the page's style-src does not govern.
    const pointer = document.body.style.pointerEvents;
    document.body.style.pointerEvents = 'auto';
    const drawn = above();
    document.body.style.pointerEvents = pointer;
    return { off, drawn, tapped };
  }, boxes.map((box) => ({ x: box.x + box.width / 2, y: box.y + box.height / 2 })));
  expect(reached, 'app elements above the overlay').toEqual({ off: [], drawn: [], tapped: [] });
}

/** A box that must be on the page. */
async function boxOf(page: Page, name: string, locator: ReturnType<Page['getByRole']>) {
  const box = await locator.boundingBox();
  expect(box, name).not.toBeNull();
  return box!;
}

/**
 * Leave a changed form page by the back button, check the guard covers it and "حفظ", then tap where
 * "حفظ" is: the tap reaches the overlay, which closes the guard and keeps the form. On a phone the page
 * is scrolled to its foot first, with the bottom bar stuck to the screen; the header's "حفظ" of a wide
 * screen stays in sight at the top.
 */
async function leaveGuardCovers(page: Page, path: RegExp) {
  if (await page.getByRole('button', { name: 'فتح القائمة' }).isVisible()) await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
  const save = await boxOf(page, 'حفظ', page.getByRole('button', { name: 'حفظ', exact: true }).filter({ visible: true }).last());
  await page.goBack();
  await expect(page.getByRole('alertdialog')).toBeVisible();
  await expectCovered(page, [save]);
  await page.mouse.click(save.x + save.width / 2, save.y + save.height / 2);
  await expect(page.getByRole('alertdialog')).toHaveCount(0);
  await expect(page).toHaveURL(path);
}

test('the leave guard covers the account form and its bar (S2-02)', async ({ page }) => {
  await register(page, emailOf('cover-account', 'owner'));
  await page.goto('/accounts');
  await page.getByRole('link', { name: 'حساب جديد' }).filter({ visible: true }).first().click();
  await expect(page.getByRole('heading', { level: 1, name: 'حساب جديد' })).toBeVisible();
  await page.getByLabel(/^اسم الحساب/).fill('صندوق الفرع');
  await leaveGuardCovers(page, /\/accounts\/new$/);
});

test('the leave guard covers the user form and its bar (S1-09)', async ({ page }) => {
  await register(page, emailOf('cover-user', 'owner'));
  await page.goto('/users');
  await page.getByRole('link', { name: 'مستخدم جديد' }).click();
  await expect(page.getByRole('heading', { level: 1, name: 'مستخدم جديد' })).toBeVisible();
  await field(page, 'الاسم').fill('ليلى حداد');
  await leaveGuardCovers(page, /\/users\/new$/);
});

test('the lock confirm covers the periods, the top bar and the sidebar (S2-04)', async ({ page }) => {
  await register(page, emailOf('cover-lock', 'owner'));
  await newFiscalYear(page);
  await page.goto('/fiscal-years');
  await page.getByRole('main').getByText('2026', { exact: true }).filter({ visible: true }).first().click();
  const menu = page.getByRole('button', { name: 'إجراءات 1', exact: true }).filter({ visible: true }).first();
  const lock = await boxOf(page, 'إجراءات 1', menu);
  await menu.click();
  await page.getByRole('menuitem', { name: 'إقفال' }).click();
  await expect(page.getByRole('alertdialog', { name: /^إقفال/ })).toBeVisible();
  await expectCovered(page, [lock]);
});

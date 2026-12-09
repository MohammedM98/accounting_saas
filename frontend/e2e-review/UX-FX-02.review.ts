import { expect, test } from '@playwright/test';
import { resetBackend } from '../e2e/support/backend';
import { emailOf, newFiscalYear, register } from '../e2e/support/page';
import { shoot } from './shoot';

// UX-FX-02: an open dialog over a page with sticky bars: the leave guard over S2-02's account form
// (on a phone, over its bottom bar) and S2-04's lock confirm over the periods.
test.beforeAll(() => resetBackend());

test('UX-FX-02 review', async ({ page }, info) => {
  await register(page, emailOf('review', 'owner'));

  // S2-02: a changed form, left by the browser's back button, asks first.
  await page.goto('/accounts');
  await page.getByRole('link', { name: 'حساب جديد' }).filter({ visible: true }).first().click();
  await expect(page.getByRole('heading', { level: 1, name: 'حساب جديد' })).toBeVisible();
  await page.getByLabel(/^اسم الحساب/).fill('صندوق الفرع');
  await page.goBack();
  await expect(page.getByRole('alertdialog')).toBeVisible();
  await shoot(page, info, 'form-leave-guard');
  await page.keyboard.press('Escape');
  await expect(page.getByRole('alertdialog')).toHaveCount(0);

  // S2-04: a year of twelve periods, then "إقفال" on the first one.
  await newFiscalYear(page);
  await page.goto('/fiscal-years');
  await page.getByRole('main').getByText('2026', { exact: true }).filter({ visible: true }).first().click();
  await page.getByRole('button', { name: 'إجراءات 1', exact: true }).filter({ visible: true }).first().click();
  await page.getByRole('menuitem', { name: 'إقفال' }).click();
  await expect(page.getByRole('alertdialog', { name: /^إقفال/ })).toBeVisible();
  await shoot(page, info, 'lock-confirm');
});

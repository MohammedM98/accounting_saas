import { expect, test, type Page } from '@playwright/test';
import { resetBackend } from '../e2e/support/backend';
import { emailOf, register } from '../e2e/support/page';
import { shoot } from './shoot';

// UX-FX-01: the unsaved-changes guard on a form page (S2-02 left by the back button) and on a dialog
// form (S1-11's branch dialog closed by Escape after typing), and S2-01's cards in a search and in the tree.
test.beforeAll(() => resetBackend());

const visible = (page: Page, name: string) => page.getByText(name, { exact: true }).filter({ visible: true }).first();

test('UX-FX-01 review', async ({ page }, info) => {
  await register(page, emailOf('review', 'owner'));

  // S2-02: a changed form, left by the browser's back button, asks first.
  await page.goto('/accounts');
  await expect(visible(page, 'الأصول')).toBeVisible();
  await page.getByRole('link', { name: 'حساب جديد' }).filter({ visible: true }).first().click();
  await expect(page.getByRole('heading', { level: 1, name: 'حساب جديد' })).toBeVisible();
  await page.getByLabel(/^اسم الحساب/).fill('صندوق الفرع');
  await page.goBack();
  await expect(page.getByRole('alertdialog')).toBeVisible();
  await shoot(page, info, 'form-leave-guard');
  await page.getByRole('alertdialog').getByRole('button', { name: 'إلغاء' }).click();
  await expect(page.getByLabel(/^اسم الحساب/)).toHaveValue('صندوق الفرع');

  // S1-11: Escape after typing in the branch dialog asks first.
  await page.getByRole('alertdialog').waitFor({ state: 'detached' });
  await page.goBack();
  await page.getByRole('alertdialog').getByRole('button', { name: 'ترك التغييرات' }).click();
  await page.goto('/branches');
  await page.getByRole('button', { name: 'فرع جديد' }).filter({ visible: true }).first().click();
  const dialog = page.getByRole('dialog', { name: 'فرع جديد' });
  await dialog.getByLabel(/^الاسم/).fill('نابلس');
  await page.keyboard.press('Escape');
  await expect(page.getByRole('alertdialog')).toBeVisible();
  await shoot(page, info, 'branch-dialog-guard');
  await page.getByRole('alertdialog').getByRole('button', { name: 'ترك التغييرات' }).click();

  // S2-01: a search's cards and the tree's cards, one layout.
  await page.goto('/accounts?search=%D8%B5%D9%86%D8%AF%D9%88%D9%82');
  await expect(visible(page, 'الصندوق الرئيسي')).toBeVisible();
  await shoot(page, info, 'accounts-search');
  await page.goto('/accounts');
  await page.getByRole('button', { name: 'فتح الأصول' }).filter({ visible: true }).first().click();
  await page.getByRole('button', { name: 'فتح الأصول المتداولة' }).filter({ visible: true }).first().click();
  await expect(visible(page, 'الصندوق الرئيسي')).toBeVisible();
  await shoot(page, info, 'accounts-tree');
});

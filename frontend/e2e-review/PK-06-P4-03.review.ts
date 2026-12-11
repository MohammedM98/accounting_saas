import { expect, test, type Page } from '@playwright/test';
import { resetBackend } from '../e2e/support/backend';
import { emailOf, get, post, register } from '../e2e/support/page';
import { shoot } from './shoot';

// S3-03 Taxes against the real backend: the seeded VAT16 with both default badges, two taxes added
// through the API of PK-06-P3-02 (one switched off), then the list, the dialog of a new tax opened on
// the system accounts, the edit dialog of VAT16, the delete question and an empty search.
test.beforeAll(() => resetBackend());

type Account = { id: number; system_key: string | null };

async function taxes(page: Page) {
  const accounts = (await (await get(page, '/api/v1/accounts?filter[postable]=1&per_page=100')).json()).data as Account[];
  const output = accounts.find((a) => a.system_key === 'vat_output')!.id;
  const input = accounts.find((a) => a.system_key === 'vat_input')!.id;
  const tax = async (code: string, name: string, rate: string) => {
    const answer = await post(page, '/api/v1/taxes', { code, name, rate, sales_account_id: output, purchase_account_id: input });
    expect(answer.status(), await answer.text()).toBe(201);
    return (await answer.json()).data.id as number;
  };
  await tax('VAT0', 'معفاة من الضريبة', '0');
  const old = await tax('VAT14.5', 'النسبة السابقة', '14.5');
  expect((await post(page, `/api/v1/taxes/${old}/deactivate`, {})).status()).toBe(200);
}

test('review: S3-03 taxes', async ({ page }, info) => {
  await register(page, emailOf('review', 'owner'));
  await taxes(page);

  await page.goto('/taxes?filter[is_active]=');
  await expect(page.getByRole('heading', { level: 1, name: 'الضرائب' })).toBeVisible();
  await expect(page.getByText('النسبة السابقة').filter({ visible: true }).first()).toBeVisible();
  await shoot(page, info, 'list');

  await page.goto('/taxes');
  await expect(page.getByText('ضريبة القيمة المضافة').filter({ visible: true }).first()).toBeVisible();
  await page.getByRole('button', { name: 'ضريبة جديدة' }).first().click();
  const dialog = page.getByRole('dialog', { name: 'ضريبة جديدة' });
  await expect(dialog.getByRole('combobox').first()).not.toHaveValue('');
  await shoot(page, info, 'new');
  await page.keyboard.press('Escape');

  await page.getByText('VAT16').filter({ visible: true }).first().click();
  const edit = page.getByRole('dialog', { name: 'تعديل ضريبة' });
  await expect(edit.getByLabel(/النسبة/)).toHaveValue('16.0000');
  await shoot(page, info, 'edit');
  await page.keyboard.press('Escape');

  await page.getByRole('button', { name: /^إجراءات/ }).filter({ visible: true }).first().click();
  await page.getByRole('menuitem', { name: 'حذف' }).click();
  await expect(page.getByRole('alertdialog')).toBeVisible();
  await shoot(page, info, 'delete');
  await page.keyboard.press('Escape');

  await page.goto('/taxes?filter[is_active]=1&search=zzz');
  await expect(page.getByText('لا ضرائب بهذا البحث')).toBeVisible();
  await shoot(page, info, 'no-match');
});

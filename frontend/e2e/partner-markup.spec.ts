import { expect, test, type Page } from '@playwright/test';
import { resetBackend } from './support/backend';
import { emailOf, field, get, post, register } from './support/page';

// PK-06-P5-01, the browser half of rules SB-10: a partner saved with markup for a name shows as that text,
// and runs nothing, against the real backend. The name goes through S3-02's form and is read where the
// screens of PK-06 print a name: S3-01's list and its question, S3-02 again, S2-06's partner picker, and,
// for a tax and a cash box of the same name, S3-03 and S3-04. shell.spec.ts holds the table alone on the mocked API.

const HOSTILE = '<img src=x onerror=alert(1)>';

/** The hostile text is on the page as text, and the page holds no image made of it. */
async function expectText(page: Page) {
  await expect(page.getByText(HOSTILE).filter({ visible: true }).first()).toBeVisible();
  await expect(page.locator('img[src="x"]')).toHaveCount(0);
}

test('SB-10 a partner named as markup shows as text and runs no script', async ({ page }) => {
  resetBackend();
  const dialogs: string[] = [];
  page.on('dialog', (dialog) => {
    dialogs.push(dialog.message());
    void dialog.dismiss();
  });
  await register(page, emailOf('markup', 'owner'));

  // S3-02, then S3-01 with the new row.
  await page.goto('/partners/new?kind=customer');
  await field(page, 'الرمز').fill('C-001');
  await field(page, 'الاسم').fill(HOSTILE);
  await page.getByRole('button', { name: 'حفظ', exact: true }).click();
  await expect(page).toHaveURL(/\/partners\?/);
  await page.reload(); // the save's toast names the party too; the list alone is read here
  await expectText(page);

  // The question before a switch-off names the party in its title.
  await page.getByRole('button', { name: /^إجراءات/ }).filter({ visible: true }).first().click();
  await page.getByRole('menuitem', { name: 'تعطيل' }).click();
  await expect(page.getByRole('alertdialog')).toContainText(HOSTILE);
  await expectText(page);
  await page.keyboard.press('Escape');

  // S3-02 on the saved party.
  const { data } = (await (await get(page, '/api/v1/partners')).json()) as { data: { id: number }[] };
  await page.goto(`/partners/${data[0]?.id}/edit`);
  await expect(field(page, 'الاسم')).toHaveValue(HOSTILE);
  await expect(page.locator('img[src="x"]')).toHaveCount(0);

  // S3-03 and S3-04: a tax and a cash box of that name.
  const accounts = (await (await get(page, '/api/v1/accounts?per_page=100')).json()) as { data: { id: number; code: string }[] };
  const account = (code: string) => accounts.data.find((row) => row.code === code)?.id;
  const currencies = (await (await get(page, '/api/v1/currencies')).json()) as { data: { id: number; is_base: boolean }[] };
  const base = currencies.data.find((row) => row.is_base)?.id;
  const tax = { code: 'X', name: HOSTILE, rate: '1', sales_account_id: account('2103'), purchase_account_id: account('1105') };
  expect((await post(page, '/api/v1/taxes', tax)).status()).toBe(201);
  const ledger = await post(page, '/api/v1/accounts', { parent_id: account('11'), code: '1108', name_ar: HOSTILE, type: 'asset', normal_balance: 'debit', currency_id: base });
  expect(ledger.status()).toBe(201);
  // S3-04 opens on the shell's branch, so the box is given it.
  const branches = (await (await get(page, '/api/v1/branches')).json()) as { data: { id: number }[] };
  const box = { type: 'cash', name: HOSTILE, branch_id: branches.data[0]?.id, currency_id: base, account_id: ((await ledger.json()) as { data: { id: number } }).data.id };
  expect((await post(page, '/api/v1/cash-accounts', box)).status()).toBe(201);
  for (const path of ['/taxes', '/cash-accounts']) {
    await page.goto(path);
    await expectText(page);
  }

  // S2-06's partner picker on a line of the receivables account; last, for a changed form asks before it is left.
  await page.goto('/journal-entries/new');
  await page.getByRole('combobox', { name: 'الحساب، السطر 1', exact: true }).fill('1102');
  await page.getByRole('option', { name: /1102/ }).click();
  await page.getByRole('combobox', { name: /، السطر 1$/ }).nth(1).click();
  await expect(page.getByRole('option', { name: HOSTILE })).toBeVisible();
  await expectText(page);

  expect(dialogs).toEqual([]);
});

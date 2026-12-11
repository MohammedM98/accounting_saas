import { expect, test, type Page } from '@playwright/test';
import { resetBackend } from '../e2e/support/backend';
import { emailOf, get, newFiscalYear, post, register } from '../e2e/support/page';
import { shoot } from './shoot';

// PK-05-P4-07 against the real backend: S2-01 with the balances and their side (today, then a chosen
// date), S2-02 of an account with a posted line (its nature locked), S1-12 with the base currency locked
// by that entry, and S2-04's "إقفال السنة": the dialog blocked by the open periods, then ready once every
// period is locked, then the closed year with its closing entry.
test.beforeAll(() => resetBackend());

/** A sale of 650.00 in cash on 10/03/2026, posted; answers the cash account's id. */
async function books(page: Page) {
  const accounts = (await (await get(page, '/api/v1/accounts?filter[postable]=1&filter[exclude_reserved]=1&per_page=100')).json()).data as { id: number; code: string; currency: unknown }[];
  const free = accounts.filter((a) => a.currency === null);
  const [cash, sales] = ['11', '4'].map((head) => free.find((a) => a.code.startsWith(head))!.id);
  const base = ((await (await get(page, '/api/v1/currencies')).json()).data as { id: number; is_base: boolean }[]).find((c) => c.is_base)!.id;
  const saved = await post(page, '/api/v1/journal-entries', {
    entry_date: '2026-03-10',
    description: 'مبيعات نقدية',
    lines: [
      { account_id: cash, currency_id: base, debit: '650.00', credit: null },
      { account_id: sales, currency_id: base, debit: null, credit: '650.00' },
    ],
  });
  expect(saved.status(), await saved.text()).toBe(201);
  const id = (await saved.json()).data.id as number;
  expect((await post(page, `/api/v1/journal-entries/${id}/post`, {})).status()).toBe(200);
  return cash;
}

test('review: the journal in S2-01, S2-02, S1-12 and S2-04', async ({ page }, info) => {
  await register(page, emailOf('review', 'owner'));
  await newFiscalYear(page);
  const cash = await books(page);
  const phone = info.project.name.startsWith('390');

  // S2-01: the top level with its balances as of today, then «الأصول» opened.
  await page.goto('/accounts');
  await expect(page.getByRole('heading', { level: 1, name: 'شجرة الحسابات' })).toBeVisible();
  await expect(page.getByText('650.00').filter({ visible: true }).first()).toBeVisible();
  await page.getByRole('button', { name: 'فتح الأصول' }).filter({ visible: true }).first().click();
  await expect(page.getByText('الأصول المتداولة').filter({ visible: true }).first()).toBeVisible();
  await shoot(page, info, 'tree-balances');

  // A balances date before the sale: every balance zero, no side.
  await page.goto('/accounts?balance_date=2026-02-28');
  await expect(page.getByText('الإيرادات', { exact: true }).filter({ visible: true }).first()).toBeVisible();
  await expect(page.getByText('650.00').filter({ visible: true })).toHaveCount(0);
  await shoot(page, info, 'tree-earlier-date');

  // S2-02: the cash account has a posted line, so its nature is locked.
  await page.goto(`/accounts/${cash}/edit`);
  await expect(page.getByText('للحساب حركات مرحَّلة، فلا تتغير طبيعته')).toBeVisible();
  await shoot(page, info, 'account-locked');

  // S1-12: the base currency is locked by the entry.
  await page.goto('/settings/company');
  await expect(page.getByText('لا تتغير بعد تسجيل أول قيد')).toBeVisible();
  await shoot(page, info, 'settings-locked');

  // S2-04: the close is blocked while periods are open.
  const year = ((await (await get(page, '/api/v1/fiscal-years')).json()).data as { id: number }[])[0]!.id;
  await page.goto(`/fiscal-years/${year}`);
  await page.getByRole('button', { name: 'إقفال السنة' }).click();
  const dialog = page.getByRole('alertdialog', { name: /^إقفال السنة/ });
  await expect(dialog.getByRole('list', { name: 'فحوص الإقفال' })).toBeVisible();
  await expect(dialog.getByRole('button', { name: 'إقفال السنة' })).toBeDisabled();
  await shoot(page, info, 'close-blocked');
  await dialog.getByRole('button', { name: 'إلغاء' }).click();

  // Every period locked: the close is offered.
  const periods = (await (await get(page, `/api/v1/periods?filter[fiscal_year_id]=${year}`)).json()).data as { id: number }[];
  for (const period of periods) expect((await post(page, `/api/v1/periods/${period.id}/lock`, {})).status()).toBe(200);
  await page.reload();
  await page.getByRole('button', { name: 'إقفال السنة' }).click();
  await expect(dialog.getByText('ربح قدره 650.00')).toBeVisible();
  await expect(dialog.getByRole('button', { name: 'إقفال السنة' })).toBeEnabled();
  await shoot(page, info, 'close-ready');

  // Closed: the strip names the closing entry, linked to S2-07.
  await dialog.getByRole('button', { name: 'إقفال السنة' }).click();
  await expect(dialog).toBeHidden();
  await expect(page.getByRole('link', { name: /^JV-2026-/ }).filter({ visible: true }).first()).toBeVisible();
  if (phone) await expect(page.getByText('مقفلة').filter({ visible: true }).first()).toBeVisible();
  await shoot(page, info, 'year-closed');
});

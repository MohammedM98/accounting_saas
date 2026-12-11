import { execFileSync } from 'node:child_process';
import { writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { expect, test, type Page } from '@playwright/test';
import { resetBackend } from '../e2e/support/backend';
import { emailOf, get, newFiscalYear, post, register } from '../e2e/support/page';
import { shoot } from './shoot';

// S2-09 General ledger, against the real backend: the empty bar, the cash account's March with an
// opening balance from February and 110 lines (two pages: the opening row, then the page's opening
// and the closing row), a range of 400 days refused beside the end date, the phone's sheet, and the
// first page of the PDF that "طباعة" prints.
test.beforeAll(() => resetBackend());

const OUT = fileURLToPath(new URL('../test-results/review', import.meta.url));

async function books(page: Page) {
  const accounts = (await (await get(page, '/api/v1/accounts?filter[postable]=1&filter[exclude_reserved]=1&per_page=100')).json()).data as { id: number; code: string; currency: unknown }[];
  const free = accounts.filter((a) => a.currency === null);
  const [cash, capital, sales, expense] = ['11', '3', '4', '5'].map((head) => free.find((a) => a.code.startsWith(head))!.id);
  const currencies = (await (await get(page, '/api/v1/currencies')).json()).data as { id: number; is_base: boolean }[];
  const base = currencies.find((c) => c.is_base)!.id;
  const center = await post(page, '/api/v1/cost-centers', { parent_id: null, code: '101', name: 'فرع نابلس', is_group: false });
  const centerId = (await center.json()).data.id as number;
  const entry = async (entry_date: string, description: string, lines: unknown[]) => {
    const saved = await post(page, '/api/v1/journal-entries', { entry_date, description, lines: lines.map((line) => ({ currency_id: base, ...(line as object) })) });
    expect(saved.status(), await saved.text()).toBe(201);
    const id = (await saved.json()).data.id as number;
    expect((await post(page, `/api/v1/journal-entries/${id}/post`, {})).status()).toBe(200);
  };
  await entry('2026-02-20', 'رأس المال المودع في الصندوق', [
    { account_id: cash, debit: '5000.00', credit: null },
    { account_id: capital, debit: null, credit: '5000.00' },
  ]);
  const count = 55;
  await entry('2026-03-05', 'مبيعات نقدية', [
    ...Array.from({ length: count }, (_, i) => ({ account_id: cash, cost_center_id: centerId, debit: '120.00', credit: null, description: `تحصيل فاتورة ${1001 + i}` })),
    { account_id: sales, debit: null, credit: '6600.00' },
  ]);
  await entry('2026-03-18', 'مصاريف نثرية', [
    { account_id: expense, debit: '1925.00', credit: null },
    ...Array.from({ length: count }, (_, i) => ({ account_id: cash, debit: null, credit: '35.00', description: `صرف سند ${2001 + i}` })),
  ]);
  return cash;
}

test('review: S2-09 general ledger', async ({ page }, info) => {
  await register(page, emailOf('review', 'owner'));
  await newFiscalYear(page);
  const cash = await books(page);
  const phone = info.project.name.startsWith('390');

  // Before an account is chosen.
  await page.goto('/reports/general-ledger');
  await expect(page.getByRole('heading', { level: 1, name: 'دفتر الأستاذ' })).toBeVisible();
  await expect(page.getByText('اختر حساباً وفترة لعرض دفتر الأستاذ')).toBeVisible();
  // The bar opens on the shell's year and branch once the shell has them.
  if (!phone) await expect(page.getByRole('textbox', { name: 'من' })).toHaveValue('01/01/2026');
  await shoot(page, info, 'empty');

  // March: the strip, the opening row and the first hundred lines.
  const march = `/reports/general-ledger?account_id=${cash}&date_from=2026-03-01&date_to=2026-03-31`;
  await page.goto(march);
  await expect(page.getByRole('group', { name: 'أرصدة الحساب' })).toContainText('5,000.00');
  await expect(page.getByText('رصيد افتتاحي').filter({ visible: true }).first()).toBeVisible();
  await shoot(page, info, 'ledger');

  // Page 2 goes on from the page's opening balance and ends on the closing balance.
  await page.getByRole('button', { name: 'الصفحة التالية' }).click();
  await expect(page.getByText('رصيد بداية الصفحة').filter({ visible: true }).first()).toBeVisible();
  await expect(page.getByText('رصيد ختامي').filter({ visible: true }).first()).toBeVisible();
  await shoot(page, info, 'page-2');

  // The phone's bar is a sheet with "عرض" at its bottom.
  if (phone) {
    await page.getByRole('button', { name: 'تصفية' }).click();
    await expect(page.getByRole('dialog', { name: 'تصفية' })).toBeVisible();
    await shoot(page, info, 'sheet');
    await page.keyboard.press('Escape');
  }

  // A range of 400 days, refused beside the end date.
  await page.goto(march);
  await expect(page.getByRole('group', { name: 'أرصدة الحساب' })).toBeVisible();
  if (phone) await page.getByRole('button', { name: 'تصفية' }).click();
  const bar = page.getByRole('form', { name: 'خيارات التقرير' }).filter({ visible: true });
  await bar.getByRole('textbox', { name: 'من' }).fill('01/01/2026');
  await bar.getByRole('textbox', { name: 'إلى' }).fill('04/02/2027');
  await bar.getByRole('button', { name: 'عرض' }).click();
  await expect(page.getByText('366').filter({ visible: true }).first()).toBeVisible();
  await shoot(page, info, 'refused');

  // The PDF that "طباعة" prints (paper is the same at every width): its first page, once.
  if (info.project.name !== '1280') return;
  const pdf = await get(page, `/api/v1/reports/general-ledger/export?format=pdf&filter[account_id]=${cash}&filter[date_from]=2026-03-01&filter[date_to]=2026-03-31`);
  expect(pdf.status()).toBe(200);
  const file = `${OUT}/${process.env.REVIEW_STEP}/print`;
  writeFileSync(`${file}.pdf`, await pdf.body());
  execFileSync('pdftoppm', ['-png', '-r', '70', '-f', '1', '-l', '1', '-singlefile', `${file}.pdf`, `${file}-1280`]);
});

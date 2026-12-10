import { expect, test, type Page } from '@playwright/test';
import { resetBackend } from '../e2e/support/backend';
import { emailOf, get, newFiscalYear, post, register } from '../e2e/support/page';
import { shoot } from './shoot';

// S2-05 Journal entries list against the real backend: posted entries, drafts and a reversal made
// through the API of PK-05-P3-05 and P3-06, then the list, the drafts filter, a draft's delete
// question, and an empty period.
test.beforeAll(() => resetBackend());

async function entries(page: Page) {
  const accounts = (await (await get(page, '/api/v1/accounts?filter[is_group]=0&per_page=100')).json()).data as { id: number; code: string }[];
  const currencies = (await (await get(page, '/api/v1/currencies')).json()).data as { id: number; is_base: boolean }[];
  const base = currencies.find((c) => c.is_base)!.id;
  const [cash, sales] = [accounts[0]!.id, accounts[accounts.length - 1]!.id];
  const save = async (date: string, description: string, amount: string, reference: string | null = null) => {
    const answer = await post(page, '/api/v1/journal-entries', {
      entry_date: date,
      description,
      reference,
      lines: [
        { account_id: cash, currency_id: base, debit: amount, credit: null },
        { account_id: sales, currency_id: base, debit: null, credit: amount },
      ],
    });
    expect(answer.status()).toBe(201);
    return (await answer.json()).data.id as number;
  };
  const book = async (id: number) => expect((await post(page, `/api/v1/journal-entries/${id}/post`, {})).status()).toBe(200);
  for (const [date, text, amount, ref] of [
    ['2026-03-02', 'إيداع رأس المال في الصندوق', '25000.00', 'CAP-01'],
    ['2026-03-05', 'مبيعات نقدية لليوم', '1840.50', null],
    ['2026-03-09', 'دفع إيجار المحل لشهر آذار', '1200.00', 'RENT-03'],
    ['2026-03-15', 'تسوية فرق صندوق', '35.25', null],
  ] as const) await book(await save(date, text, amount, ref));
  const reversed = await save('2026-03-18', 'قيد خاطئ يُعكس', '300.00');
  await book(reversed);
  expect((await post(page, `/api/v1/journal-entries/${reversed}/reverse`, { entry_date: '2026-03-19', description: 'عكس القيد الخاطئ' })).status()).toBe(201);
  await save('2026-03-20', 'مصروف كهرباء بانتظار الفاتورة', '410.00');
  await save('2026-03-22', 'شراء قرطاسية', '96.75', 'INV-778');
}

test('review: S2-05 journal entries list', async ({ page }, info) => {
  await register(page, emailOf('review', 'owner'));
  await newFiscalYear(page);
  await entries(page);

  const march = '/journal-entries?filter[branch_id]=&filter[date_from]=2026-03-01&filter[date_to]=2026-03-31';
  await page.goto(march);
  await expect(page.getByRole('heading', { level: 1, name: 'القيود اليومية' })).toBeVisible();
  await expect(page.getByText('شراء قرطاسية').filter({ visible: true }).first()).toBeVisible();
  await shoot(page, info, 'list');

  await page.goto(`${march}&filter[status]=draft`);
  await expect(page.getByText('شراء قرطاسية').filter({ visible: true }).first()).toBeVisible();
  await expect(page.getByText('إيداع رأس المال في الصندوق').filter({ visible: true })).toHaveCount(0);
  await shoot(page, info, 'drafts');

  await page.getByRole('button', { name: /^إجراءات/ }).filter({ visible: true }).first().click();
  await page.getByRole('menuitem', { name: 'حذف' }).click();
  await expect(page.getByRole('alertdialog')).toBeVisible();
  await shoot(page, info, 'delete');
  await page.keyboard.press('Escape');

  await page.goto('/journal-entries?filter[branch_id]=&filter[date_from]=2026-06-01&filter[date_to]=2026-06-30');
  await expect(page.getByText('لا قيود في هذه الفترة')).toBeVisible();
  await shoot(page, info, 'empty');
});

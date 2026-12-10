import { expect, test, type Page } from '@playwright/test';
import { resetBackend } from '../e2e/support/backend';
import { emailOf, get, newFiscalYear, post, register } from '../e2e/support/page';
import { shoot } from './shoot';

// S2-06 Journal entry form, part 2, against the real backend: the lines with cost center, currency, rate
// and base columns, the totals from the preview (balanced, unbalanced, with a rounding line), and `=`
// filling the difference on a new line.
test.beforeAll(() => resetBackend());

async function drafts(page: Page) {
  const accounts = (await (await get(page, '/api/v1/accounts?filter[postable]=1&filter[exclude_reserved]=1&per_page=100')).json()).data as { id: number; code: string; currency: unknown }[];
  const currencies = (await (await get(page, '/api/v1/currencies')).json()).data as { id: number; code: string; is_base: boolean }[];
  const base = currencies.find((c) => c.is_base)!.id;
  const usd = currencies.find((c) => c.code === 'USD')!.id;
  expect((await post(page, '/api/v1/exchange-rates', { currency_id: usd, rate_date: '2026-03-01', rate: '3.70' })).status()).toBe(201);
  const center = await post(page, '/api/v1/cost-centers', { parent_id: null, code: '101', name: 'فرع نابلس', is_group: false });
  expect(center.status()).toBe(201);
  const centerId = (await center.json()).data.id as number;
  const free = accounts.filter((a) => a.currency === null);
  const [cash, sales] = [free.find((a) => a.code.startsWith('11'))!.id, free.find((a) => a.code.startsWith('4'))!.id];
  const save = async (description: string, lines: Record<string, unknown>[]) => {
    const answer = await post(page, '/api/v1/journal-entries', { entry_date: '2026-03-05', description, reference: 'INV-778', lines });
    expect(answer.status()).toBe(201);
    return (await answer.json()).data.id as number;
  };
  return {
    foreign: await save('بيع بالدولار', [
      { account_id: cash, cost_center_id: centerId, currency_id: usd, exchange_rate: '3.70', debit: '100.00', credit: null, description: 'تحصيل نقدي بالدولار' },
      { account_id: sales, currency_id: base, debit: null, credit: '370.00' },
    ]),
    rounding: await save('بيع بالدولار بفرق تقريب', [
      { account_id: cash, currency_id: usd, exchange_rate: '3.70', debit: '100.00', credit: null },
      { account_id: sales, currency_id: base, debit: null, credit: '370.03' },
    ]),
    unbalanced: await save('مبيعات بفرق لم يُسوَّ', [
      { account_id: cash, currency_id: base, debit: '100.00', credit: null },
      { account_id: sales, currency_id: base, debit: null, credit: '90.00' },
    ]),
  };
}

const totals = (page: Page) => page.getByRole('group', { name: 'مجاميع القيد' }).filter({ visible: true }).first();

test('review: S2-06 journal entry form, part 2', async ({ page }, info) => {
  await register(page, emailOf('review', 'owner'));
  await newFiscalYear(page);
  const { foreign, rounding, unbalanced } = await drafts(page);

  await page.goto('/journal-entries/new');
  await expect(page.getByRole('combobox', { name: 'الحساب، السطر 2' })).toBeVisible();
  await expect(totals(page)).toContainText('0.00');
  await shoot(page, info, 'new');

  await page.goto(`/journal-entries/${foreign}/edit`);
  await expect(page.getByRole('textbox', { name: 'سعر الصرف، السطر 1' })).toHaveValue('3.70000000');
  await expect(totals(page)).toContainText('370.00');
  await expect(totals(page)).toContainText('متوازن');
  await shoot(page, info, 'foreign');
  // The base columns, past the sideways scroll of the lines on a wide screen.
  await page.getByRole('columnheader', { name: 'دائن بعملة الأساس' }).or(page.getByText('دائن بعملة الأساس').first()).first().scrollIntoViewIfNeeded();
  await shoot(page, info, 'foreign-base');

  await page.goto(`/journal-entries/${rounding}/edit`);
  await expect(totals(page)).toContainText('سطر فرق التقريب');
  await shoot(page, info, 'rounding');

  await page.goto(`/journal-entries/${unbalanced}/edit`);
  await expect(totals(page)).toContainText('غير متوازن');
  await shoot(page, info, 'unbalanced');

  // A third line, its account picked, and `=` in its credit fills the preview's difference.
  await page.getByRole('button', { name: 'إضافة سطر' }).click();
  const account = page.getByRole('combobox', { name: 'الحساب، السطر 3' });
  await account.fill('الصندوق');
  await page.getByRole('option').first().click();
  const credit = page.getByRole('textbox', { name: 'دائن، السطر 3' });
  await credit.focus();
  await credit.press('=');
  await expect(credit).toHaveValue('10.00');
  await credit.blur();
  await expect(totals(page)).toContainText('متوازن');
  await expect(totals(page)).not.toContainText('غير متوازن');
  await shoot(page, info, 'equals');
});

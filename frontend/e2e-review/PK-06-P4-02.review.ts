import { expect, test, type Page } from '@playwright/test';
import { resetBackend } from '../e2e/support/backend';
import { emailOf, get, newFiscalYear, post, register } from '../e2e/support/page';
import { shoot } from './shoot';

// S3-02 Party form against the real backend: a new customer (empty, then refused for a taken code),
// a new supplier, and the edit of a party of both kinds with booked lines (V-17), its balance strip
// from posted manual entries that name it on its control accounts (V-15) and its two accounts disabled.
test.beforeAll(() => resetBackend());

type Account = { id: number; system_key: string | null; type: string };

async function amal(page: Page): Promise<number> {
  const accounts = (await (await get(page, '/api/v1/accounts?filter[is_group]=0&per_page=100')).json()).data as Account[];
  const base = ((await (await get(page, '/api/v1/currencies')).json()).data as { id: number; is_base: boolean }[]).find((c) => c.is_base)!.id;
  const receivables = accounts.find((a) => a.system_key === 'receivables')!.id;
  const payables = accounts.find((a) => a.system_key === 'payables')!.id;
  const revenue = accounts.find((a) => a.type === 'revenue')!.id;
  const expense = accounts.find((a) => a.type === 'expense')!.id;
  const made = await post(page, '/api/v1/partners', {
    code: 'B001',
    name: 'شركة الأمل للتجارة العامة',
    is_customer: true,
    is_supplier: true,
    phone: '0597444555',
    email: 'info@alamal.ps',
    address: 'نابلس، شارع فيصل، مقابل البلدية',
    tax_number: '562871234',
    credit_limit: '15000.00',
    payment_terms_days: 30,
  });
  expect(made.status(), await made.text()).toBe(201);
  const id = (await made.json()).data.id as number;
  const book = async (description: string, lines: Record<string, unknown>[]) => {
    const saved = await post(page, '/api/v1/journal-entries', { entry_date: '2026-03-10', description, lines: lines.map((line) => ({ currency_id: base, debit: null, credit: null, ...line })) });
    expect(saved.status(), await saved.text()).toBe(201);
    expect((await post(page, `/api/v1/journal-entries/${(await saved.json()).data.id}/post`, {})).status()).toBe(200);
  };
  await book('مبيعات آجلة لشركة الأمل', [
    { account_id: receivables, partner_id: id, debit: '9800.50' },
    { account_id: revenue, credit: '9800.50' },
  ]);
  await book('مشتريات آجلة من شركة الأمل', [
    { account_id: expense, debit: '2150.00' },
    { account_id: payables, partner_id: id, credit: '2150.00' },
  ]);
  return id;
}

test('review: S3-02 party form', async ({ page }, info) => {
  await register(page, emailOf('review', 'owner'));
  await newFiscalYear(page);
  const id = await amal(page);

  await page.goto('/partners/new?kind=customer');
  await expect(page.getByRole('heading', { level: 1, name: 'عميل جديد' })).toBeVisible();
  await shoot(page, info, 'new-customer');

  await page.getByLabel(/^الرمز/).fill('B001');
  await page.getByLabel(/^الاسم/).fill('شركة النور للمقاولات');
  await page.getByRole('button', { name: 'حفظ', exact: true }).filter({ visible: true }).first().click();
  await expect(page.getByText('لم يُحفظ الطرف: صحّح الحقول المعلَّمة ثم احفظ')).toBeVisible();
  await shoot(page, info, 'code-taken');

  await page.goto('/partners/new?kind=supplier');
  await expect(page.getByRole('heading', { level: 1, name: 'مورد جديد' })).toBeVisible();
  await shoot(page, info, 'new-supplier');

  await page.goto(`/partners/${id}/edit`);
  await expect(page.getByRole('heading', { level: 1, name: 'B001 شركة الأمل للتجارة العامة' })).toBeVisible();
  await expect(page.getByText('للطرف حركات مرحَّلة، فلا يتغير حساب الذمم')).toBeVisible();
  await expect(page.getByRole('group', { name: 'الرصيد حتى اليوم' })).toBeVisible();
  await shoot(page, info, 'edit-with-postings');
});

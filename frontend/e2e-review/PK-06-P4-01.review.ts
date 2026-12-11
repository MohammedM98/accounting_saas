import { expect, test, type Page } from '@playwright/test';
import { resetBackend } from '../e2e/support/backend';
import { emailOf, get, newFiscalYear, post, register } from '../e2e/support/page';
import { shoot } from './shoot';

// S3-01 Parties list against the real backend: customers and suppliers made through the API of
// PK-06-P3-03, balances from posted manual entries that name them on their control accounts (V-15),
// then the customers' list with its strip, the suppliers' list, the list of both kinds, the switch-off
// question with its balance line, and an empty search.
test.beforeAll(() => resetBackend());

type Account = { id: number; system_key: string | null; is_group: boolean; type: string };

async function parties(page: Page) {
  const accounts = (await (await get(page, '/api/v1/accounts?filter[is_group]=0&per_page=100')).json()).data as Account[];
  const currencies = (await (await get(page, '/api/v1/currencies')).json()).data as { id: number; code: string; is_base: boolean }[];
  const base = currencies.find((c) => c.is_base)!.id;
  const usd = currencies.find((c) => c.code === 'USD')?.id ?? null;
  const receivables = accounts.find((a) => a.system_key === 'receivables')!.id;
  const payables = accounts.find((a) => a.system_key === 'payables')!.id;
  const revenue = accounts.find((a) => a.type === 'revenue')!.id;
  const expense = accounts.find((a) => a.type === 'expense')!.id;

  const party = async (body: Record<string, unknown>) => {
    const answer = await post(page, '/api/v1/partners', { is_customer: false, is_supplier: false, ...body });
    expect(answer.status(), await answer.text()).toBe(201);
    return (await answer.json()).data.id as number;
  };
  const book = async (date: string, description: string, lines: Record<string, unknown>[]) => {
    const saved = await post(page, '/api/v1/journal-entries', { entry_date: date, description, lines: lines.map((line) => ({ currency_id: base, debit: null, credit: null, ...line })) });
    expect(saved.status(), await saved.text()).toBe(201);
    const id = (await saved.json()).data.id as number;
    expect((await post(page, `/api/v1/journal-entries/${id}/post`, {})).status()).toBe(200);
  };

  const noor = await party({ code: 'C001', name: 'شركة النور للمقاولات', is_customer: true, phone: '0599123456', tax_number: '562871234', credit_limit: '5000.00' });
  const diya = await party({ code: 'C002', name: 'مؤسسة الضياء للأدوات الكهربائية', is_customer: true, phone: '022987654', credit_limit: '20000.00' });
  await party({ code: 'C003', name: 'مطعم بيت جدّي', is_customer: true, phone: '0568111222' });
  const amal = await party({ code: 'B001', name: 'شركة الأمل للتجارة العامة', is_customer: true, is_supplier: true, phone: '0597444555', currency_id: usd });
  const rayyan = await party({ code: 'S001', name: 'مصنع الريان للبلاستيك', is_supplier: true, phone: '092345678', tax_number: '563001122' });
  await party({ code: 'S002', name: 'مكتبة القدس', is_supplier: true });

  await book('2026-03-03', 'مبيعات آجلة لشركة النور', [
    { account_id: receivables, partner_id: noor, debit: '6200.00' },
    { account_id: revenue, credit: '6200.00' },
  ]);
  await book('2026-03-07', 'مبيعات آجلة لمؤسسة الضياء', [
    { account_id: receivables, partner_id: diya, debit: '12450.75' },
    { account_id: revenue, credit: '12450.75' },
  ]);
  await book('2026-03-10', 'مبيعات آجلة لشركة الأمل', [
    { account_id: receivables, partner_id: amal, debit: '980.00' },
    { account_id: revenue, credit: '980.00' },
  ]);
  await book('2026-03-12', 'مشتريات آجلة من مصنع الريان', [
    { account_id: expense, debit: '8730.40' },
    { account_id: payables, partner_id: rayyan, credit: '8730.40' },
  ]);
  await book('2026-03-14', 'مشتريات آجلة من شركة الأمل', [
    { account_id: expense, debit: '2150.00' },
    { account_id: payables, partner_id: amal, credit: '2150.00' },
  ]);
}

test('review: S3-01 parties list', async ({ page }, info) => {
  await register(page, emailOf('review', 'owner'));
  await newFiscalYear(page);
  await parties(page);

  await page.goto('/partners?kind=customer');
  await expect(page.getByRole('heading', { level: 1, name: 'العملاء' })).toBeVisible();
  await expect(page.getByText('شركة النور للمقاولات').filter({ visible: true }).first()).toBeVisible();
  await expect(page.getByRole('group', { name: 'إحصاءات القائمة' })).toBeVisible();
  await shoot(page, info, 'customers');

  await page.goto('/partners?kind=supplier');
  await expect(page.getByRole('heading', { level: 1, name: 'الموردون' })).toBeVisible();
  await expect(page.getByText('مصنع الريان للبلاستيك').filter({ visible: true }).first()).toBeVisible();
  await expect(page.getByRole('group', { name: 'إحصاءات القائمة' })).toBeVisible();
  await shoot(page, info, 'suppliers');

  await page.goto('/partners');
  await expect(page.getByRole('heading', { level: 1, name: 'العملاء والموردون' })).toBeVisible();
  await expect(page.getByText('شركة الأمل للتجارة العامة').filter({ visible: true }).first()).toBeVisible();
  await expect(page.getByRole('group', { name: 'إحصاءات القائمة' })).toBeVisible();
  await shoot(page, info, 'all');

  await page.goto('/partners?kind=customer');
  await expect(page.getByText('شركة النور للمقاولات').filter({ visible: true }).first()).toBeVisible();
  await page.getByRole('button', { name: /^إجراءات/ }).filter({ visible: true }).first().click();
  await page.getByRole('menuitem', { name: 'تعطيل' }).click();
  await expect(page.getByRole('alertdialog')).toBeVisible();
  await shoot(page, info, 'deactivate');
  await page.keyboard.press('Escape');

  await page.goto('/partners?kind=customer&filter[is_active]=1&search=zzz');
  await expect(page.getByText('لا نتائج بهذا البحث')).toBeVisible();
  await shoot(page, info, 'no-match');
});

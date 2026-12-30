import { fileURLToPath } from 'node:url';
import { expect, test, type Page, type TestInfo } from '@playwright/test';
import { resetBackend } from '../e2e/support/backend';
import { emailOf, field, get, newFiscalYear, post, register } from '../e2e/support/page';
import { shoot } from './shoot';

// UI-FX-11: the toast beside what the user needs next (a form's bar, a page's main action, the bulk bar, a
// dialog), and document numbers inside texts. The toast's shots are the screen alone, as a person sees it.
test.beforeAll(() => resetBackend());

const OUT = fileURLToPath(new URL('../test-results/review', import.meta.url));

async function screen(page: Page, info: TestInfo, name: string) {
  await page.evaluate((on) => document.documentElement.classList.toggle('dark', on), info.project.use.colorScheme === 'dark');
  await page.locator('ol > [data-state=open]').first().waitFor();
  await page.waitForTimeout(400); // the colours change over a moment
  await page.screenshot({ path: `${OUT}/${process.env.REVIEW_STEP}/${name}-${info.project.name}.png`, animations: 'disabled' });
}

test('review: the toast', async ({ page }, info) => {
  await register(page, emailOf('review', 'owner'));
  await screen(page, info, 'toast-form');
  await page.goto('/branches');
  const add = async (code: string, name: string) => {
    await page.getByRole('button', { name: 'فرع جديد' }).click();
    await field(page, 'الرمز').fill(code);
    await field(page, 'الاسم').fill(name);
    await page.getByRole('dialog').getByRole('button', { name: 'حفظ', exact: true }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
  };
  await add('02', 'نابلس');
  await screen(page, info, 'toast-list');
  await page.getByRole('button', { name: 'فرع جديد' }).click();
  await expect(page.getByRole('dialog')).toBeVisible();
  await screen(page, info, 'toast-dialog');
  if (!info.project.name.startsWith('390')) return;
  await page.getByRole('dialog').getByRole('button', { name: 'إلغاء' }).click();
  await page.getByRole('button', { name: 'تصفية' }).click();
  await screen(page, info, 'toast-filters');
});

test('review: a document number inside a text', async ({ page }, info) => {
  await register(page, emailOf('number', 'owner'));
  await newFiscalYear(page);
  const accounts = (await (await get(page, '/api/v1/accounts?filter[postable]=1&filter[exclude_reserved]=1&per_page=100')).json()).data as { id: number; code: string; currency: unknown }[];
  const currency = ((await (await get(page, '/api/v1/currencies')).json()).data as { id: number; is_base: boolean }[]).find((c) => c.is_base)!.id;
  const [cash, sales] = ['11', '4'].map((code) => accounts.find((a) => a.currency === null && a.code.startsWith(code))!.id);
  const entry = await post(page, '/api/v1/journal-entries', {
    entry_date: '2026-03-05',
    description: 'فاتورة مبيعات SI-2026-00001',
    lines: [
      { account_id: cash, currency_id: currency, debit: '100.00', credit: null },
      { account_id: sales, currency_id: currency, debit: null, credit: '100.00' },
    ],
  });
  const id = (await entry.json()).data.id as number;
  expect((await post(page, `/api/v1/journal-entries/${id}/post`, {})).status()).toBe(200);
  expect((await post(page, `/api/v1/journal-entries/${id}/reverse`, { entry_date: '2026-03-05', description: 'عكس القيد JV-2026-00001' })).status()).toBe(201);

  await page.goto(`/journal-entries/${id}`);
  await expect(page.getByText('هذا القيد معكوس بالقيد')).toBeVisible();
  await shoot(page, info, 'number-entry');
  await page.goto('/journal-entries?filter[date_from]=2026-03-01&filter[date_to]=2026-03-31&filter[branch_id]=');
  await expect(page.locator('main').getByText('عكس القيد').filter({ visible: true }).first()).toBeVisible();
  await shoot(page, info, 'number-list');
});

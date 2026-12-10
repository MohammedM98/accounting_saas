import { expect, test, type Page } from '@playwright/test';
import { resetBackend } from '../e2e/support/backend';
import { emailOf, get, newFiscalYear, post, register } from '../e2e/support/page';
import { shoot } from './shoot';

// S2-06 Journal entry form, part 1, against the real backend: a new entry, a saved draft, its unsaved
// mark, a date refused beside its field, the posting confirmation with the preview's numbers, an
// unbalanced draft refused at posting, and the delete question.
test.beforeAll(() => resetBackend());

async function drafts(page: Page) {
  const accounts = (await (await get(page, '/api/v1/accounts?filter[postable]=1&filter[exclude_reserved]=1&per_page=100')).json()).data as { id: number; code: string }[];
  const currencies = (await (await get(page, '/api/v1/currencies')).json()).data as { id: number; is_base: boolean }[];
  const base = currencies.find((c) => c.is_base)!.id;
  const [cash, sales] = [accounts[0]!.id, accounts[accounts.length - 1]!.id];
  const save = async (description: string, debit: string, credit: string) => {
    const answer = await post(page, '/api/v1/journal-entries', {
      entry_date: '2026-03-05',
      description,
      reference: 'INV-778',
      lines: [
        { account_id: cash, currency_id: base, debit, credit: null, description: 'نقداً في الصندوق الرئيسي' },
        { account_id: sales, currency_id: base, debit: null, credit },
      ],
    });
    expect(answer.status()).toBe(201);
    return (await answer.json()).data.id as number;
  };
  return { balanced: await save('مبيعات نقدية لليوم', '1840.50', '1840.50'), unbalanced: await save('مبيعات بفرق لم يُسوَّ', '100.00', '90.00') };
}

test('review: S2-06 journal entry form, part 1', async ({ page }, info) => {
  await register(page, emailOf('review', 'owner'));
  await newFiscalYear(page);
  const { balanced, unbalanced } = await drafts(page);

  await page.goto('/journal-entries/new');
  await expect(page.getByRole('heading', { level: 1, name: 'قيد يومية جديد' })).toBeVisible();
  await expect(page.getByRole('combobox', { name: 'الحساب، السطر 2' })).toBeVisible();
  await shoot(page, info, 'new');

  await page.goto(`/journal-entries/${balanced}/edit`);
  await expect(page.getByRole('textbox', { name: 'بيان السطر، السطر 1' })).toHaveValue('نقداً في الصندوق الرئيسي');
  await shoot(page, info, 'draft');

  await page.getByLabel(/^التاريخ/).fill('01/01/2031');
  await expect(page.getByText('تغييرات غير محفوظة').first()).toBeVisible();
  await page.getByRole('button', { name: 'حفظ كمسودة' }).filter({ visible: true }).first().click();
  await expect(page.getByLabel(/^التاريخ/)).toHaveAttribute('aria-invalid', 'true');
  await shoot(page, info, 'refused');

  await page.getByLabel(/^التاريخ/).fill('05/03/2026');
  await page.getByRole('button', { name: 'ترحيل' }).filter({ visible: true }).first().click();
  await expect(page.getByRole('alertdialog')).toContainText('بمجموع مدين ودائن');
  await shoot(page, info, 'post');
  await page.getByRole('alertdialog').getByRole('button', { name: 'إلغاء' }).click();

  await page.getByRole('button', { name: 'المزيد' }).filter({ visible: true }).first().click();
  await page.getByRole('menuitem', { name: 'حذف المسودة' }).click();
  await expect(page.getByRole('alertdialog')).toBeVisible();
  await shoot(page, info, 'delete');
  await page.keyboard.press('Escape');

  await page.goto(`/journal-entries/${unbalanced}/edit`);
  await page.getByRole('button', { name: 'ترحيل' }).filter({ visible: true }).first().click();
  await expect(page.getByRole('alertdialog')).toContainText('بمجموع');
  await page.getByRole('alertdialog').getByRole('button', { name: 'ترحيل' }).click();
  await expect(page.getByRole('alert').first()).toBeVisible();
  await shoot(page, info, 'unbalanced');
});

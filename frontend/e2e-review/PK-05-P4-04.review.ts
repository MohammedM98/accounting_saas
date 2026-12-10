import { expect, test, type Page } from '@playwright/test';
import { resetBackend } from '../e2e/support/backend';
import { emailOf, get, newFiscalYear, post, register } from '../e2e/support/page';
import { shoot } from './shoot';

// S2-07 Journal entry view and print, against the real backend: a posted entry in two currencies with a
// cost center, its reversal dialog, the reversed entry with its banner, the reversing entry with its own,
// the print layout on its route and the view as the browser prints it.
test.beforeAll(() => resetBackend());

async function posted(page: Page) {
  const accounts = (await (await get(page, '/api/v1/accounts?filter[postable]=1&filter[exclude_reserved]=1&per_page=100')).json()).data as { id: number; code: string; currency: unknown }[];
  const currencies = (await (await get(page, '/api/v1/currencies')).json()).data as { id: number; code: string; is_base: boolean }[];
  const base = currencies.find((c) => c.is_base)!.id;
  const usd = currencies.find((c) => c.code === 'USD')!.id;
  expect((await post(page, '/api/v1/exchange-rates', { currency_id: usd, rate_date: '2026-03-01', rate: '3.70' })).status()).toBe(201);
  const center = await post(page, '/api/v1/cost-centers', { parent_id: null, code: '101', name: 'فرع نابلس', is_group: false });
  const centerId = (await center.json()).data.id as number;
  const free = accounts.filter((a) => a.currency === null);
  const [cash, sales] = [free.find((a) => a.code.startsWith('11'))!.id, free.find((a) => a.code.startsWith('4'))!.id];
  const make = async (description: string) => {
    const saved = await post(page, '/api/v1/journal-entries', {
      entry_date: '2026-03-05',
      description,
      reference: 'INV-778',
      lines: [
        { account_id: cash, cost_center_id: centerId, currency_id: usd, exchange_rate: '3.70', debit: '100.00', credit: null, description: 'تحصيل نقدي بالدولار' },
        { account_id: cash, currency_id: base, debit: '130.00', credit: null },
        { account_id: sales, currency_id: base, debit: null, credit: '500.00' },
      ],
    });
    expect(saved.status()).toBe(201);
    const id = (await saved.json()).data.id as number;
    expect((await post(page, `/api/v1/journal-entries/${id}/post`, {})).status()).toBe(200);
    return id;
  };
  return { open: await make('بيع نقدي بالدولار والشيكل'), reversed: await make('بيع أُدخل مرتين') };
}

test('review: S2-07 journal entry view and print', async ({ page }, info) => {
  await register(page, emailOf('review', 'owner'));
  await newFiscalYear(page);
  const entries = await posted(page);

  await page.goto(`/journal-entries/${entries.open}`);
  await expect(page.getByRole('heading', { level: 1, name: /JV-/ })).toBeVisible();
  await expect(page.getByRole('group', { name: 'مجاميع القيد' }).first()).toContainText('500.00');
  await shoot(page, info, 'posted');

  await page.getByRole('button', { name: 'عكس القيد' }).click();
  const dialog = page.getByRole('dialog', { name: 'عكس القيد' });
  await dialog.getByLabel(/^تاريخ القيد العاكس/).fill('20/03/2026');
  await expect(dialog).toContainText('500.00');
  await shoot(page, info, 'reverse-dialog');

  // The second entry, reversed: the view of the reversing entry, then the original with its banner.
  await page.goto(`/journal-entries/${entries.reversed}`);
  await page.getByRole('button', { name: 'عكس القيد' }).click();
  await page.getByRole('dialog', { name: 'عكس القيد' }).getByLabel(/^تاريخ القيد العاكس/).fill('20/03/2026');
  await page.getByRole('dialog', { name: 'عكس القيد' }).getByRole('button', { name: 'عكس', exact: true }).click();
  await expect(page.getByText('هذا القيد يعكس القيد')).toBeVisible();
  await shoot(page, info, 'reversing');
  await page.goto(`/journal-entries/${entries.reversed}`);
  await expect(page.getByText('هذا القيد معكوس بالقيد')).toBeVisible();
  await shoot(page, info, 'reversed');

  await page.goto(`/journal-entries/${entries.open}/print`);
  await expect(page.locator('[data-print-sheet]')).toContainText('اعتمده');
  await shoot(page, info, 'print');

  // The view as the browser prints it (the button or Ctrl+P): the sheet alone. Paper is A4 whatever the
  // screen, so the print media is emulated at the wide width only.
  if (info.project.name.startsWith('390')) return;
  await page.goto(`/journal-entries/${entries.open}`);
  await expect(page.getByRole('heading', { level: 1, name: /JV-/ })).toBeVisible();
  await page.emulateMedia({ media: 'print' });
  await shoot(page, info, 'printed');
  await page.emulateMedia({ media: 'screen' });
});

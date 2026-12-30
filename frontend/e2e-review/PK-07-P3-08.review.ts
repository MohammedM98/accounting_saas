import { expect, test, type Page } from '@playwright/test';
import { resetBackend } from '../e2e/support/backend';
import { emailOf, get, newFiscalYear, post, register } from '../e2e/support/page';
import { shoot } from './shoot';

// S2-07's banner on the entry of an approved sales invoice, against the real backend: the document's name, then the
// number source_number gives; and the reversing entry, whose link is a number alone.
test.beforeAll(() => resetBackend());

async function invoiceEntry(page: Page) {
  const list = async (path: string) => (await (await get(page, path)).json()).data as { id: number; code: string; is_base?: boolean }[];
  const sales = (await list('/api/v1/accounts?filter[postable]=1&per_page=100')).find((a) => a.code === '4101')!.id;
  const currency_id = (await list('/api/v1/currencies')).find((c) => c.is_base)!.id;
  const send = async (path: string, body: unknown) => {
    const answer = await post(page, path, body);
    expect(answer.ok(), await answer.text()).toBe(true);
    return (await answer.json()).data as { id: number; number: string; journal_entry: { id: number } | null };
  };
  const partner = await send('/api/v1/partners', { code: 'C-001', name: 'شركة الأمل للمواد الغذائية', is_customer: true, is_supplier: false });
  const draft = await send('/api/v1/invoices', {
    type: 'sales',
    partner_id: partner.id,
    invoice_date: '2026-03-05',
    currency_id,
    prices_include_tax: false,
    items: [{ description: 'دقيق 25 كغم', account_id: sales, quantity: '10', unit_price: '50.00' }],
  });
  const { number } = await send(`/api/v1/invoices/${draft.id}/approve`, {});
  const [entry] = await list('/api/v1/journal-entries');
  return { number, id: entry.id, sales, currency_id, send };
}

test('review: S2-07 the source of an invoice entry', async ({ page }, info) => {
  await register(page, emailOf('review', 'owner'));
  await newFiscalYear(page);
  const { number, id, sales, currency_id, send } = await invoiceEntry(page);

  await page.goto(`/journal-entries/${id}`);
  const link = page.getByRole('link', { name: `فاتورة مبيعات ${number}` });
  await expect(link).toHaveAttribute('href', /^\/invoices\/\d+$/);
  // Right to left, the name starts at the right of the number.
  const [name, digits] = await link.locator('bdi').evaluate((bdi, digitsAt) => {
    const left = (from: number, to: number) => {
      const range = document.createRange();
      range.setStart(bdi.firstChild!, from);
      range.setEnd(bdi.firstChild!, to);
      return range.getBoundingClientRect().left;
    };
    return [left(0, 1), left(digitsAt, digitsAt + 1)];
  }, 'فاتورة مبيعات '.length);
  if (!info.project.name.startsWith('390')) expect(name).toBeGreaterThan(digits); // a phone may break the line between them
  await shoot(page, info, 'invoice-entry');

  const manual = await send('/api/v1/journal-entries', {
    entry_date: '2026-03-05',
    description: 'بيع نقدي',
    lines: [
      { account_id: sales, currency_id, debit: '10.00', credit: null },
      { account_id: sales, currency_id, debit: null, credit: '10.00' },
    ],
  });
  await send(`/api/v1/journal-entries/${manual.id}/post`, {});
  const reversal = await send(`/api/v1/journal-entries/${manual.id}/reverse`, { entry_date: '2026-03-20', description: 'عكس' });
  await page.goto(`/journal-entries/${reversal.id}`);
  await expect(page.getByText('هذا القيد يعكس القيد')).toBeVisible();
  await shoot(page, info, 'reversing');
});

import { execFileSync } from 'node:child_process';
import { mkdirSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { expect, test, type Page } from '@playwright/test';
import { resetBackend } from '../e2e/support/backend';
import { emailOf, get, newFiscalYear, post, register } from '../e2e/support/page';
import { shoot } from './shoot';

// The parties in the books (PK-06-P4-05) against the real backend: S2-06 with its partner picker and the
// server's refusal of a line without one, S2-07 with the partner of each line, S2-05 filtered by one, S2-09
// filtered by one, S1-12's two default taxes, and the entry's two papers (the view's own print, the PDF).
test.beforeAll(() => resetBackend());

const OUT = fileURLToPath(new URL('../test-results/review', import.meta.url));

async function books(page: Page) {
  const accounts = (await (await get(page, '/api/v1/accounts?filter[postable]=1&per_page=100')).json()).data as { id: number; code: string; currency: unknown; is_control: boolean }[];
  const free = accounts.filter((a) => a.currency === null && !a.is_control);
  const [cash, sales] = ['11', '4'].map((head) => free.find((a) => a.code.startsWith(head))!.id);
  const receivables = accounts.find((a) => a.is_control && a.code.startsWith('11'))!.id;
  const currency_id = ((await (await get(page, '/api/v1/currencies')).json()).data as { id: number; is_base: boolean }[]).find((c) => c.is_base)!.id;
  const create = async (path: string, body: unknown) => {
    const answer = await post(page, path, body);
    expect(answer.status(), await answer.text()).toBe(201);
    return (await answer.json()).data.id as number;
  };
  const partner = (code: string, name: string) => create('/api/v1/partners', { code, name, is_customer: true, is_supplier: false });
  const amal = await partner('C-001', 'شركة الأمل للمواد الغذائية');
  const bakery = await partner('C-002', 'مخبز السلام');
  const entry = async (entry_date: string, description: string, partner_id: number, amount: string, contra: number, side: 'debit' | 'credit') => {
    const other = side === 'debit' ? 'credit' : 'debit';
    const id = await create('/api/v1/journal-entries', {
      entry_date,
      description,
      lines: [
        { account_id: receivables, partner_id, currency_id, debit: null, credit: null, [side]: amount },
        { account_id: contra, currency_id, debit: null, credit: null, [other]: amount },
      ],
    });
    const posted = await post(page, `/api/v1/journal-entries/${id}/post`, {});
    expect(posted.status(), await posted.text()).toBe(200);
    return id;
  };
  await entry('2026-02-12', 'فاتورة شباط الآجلة', amal, '1850.00', sales!, 'debit');
  const sold = await entry('2026-03-05', 'فاتورة آذار الآجلة', amal, '24680.50', sales!, 'debit');
  await entry('2026-03-09', 'فاتورة خبز', bakery, '640.00', sales!, 'debit');
  await entry('2026-03-20', 'دفعة على الحساب', amal, '10000.00', cash!, 'credit');
  // An entry that names no party, for the paper without the column.
  const plain = await create('/api/v1/journal-entries', {
    entry_date: '2026-03-25',
    description: 'مبيعات نقدية',
    lines: [{ account_id: cash, currency_id, debit: '90.00', credit: null }, { account_id: sales, currency_id, debit: null, credit: '90.00' }],
  });
  expect((await post(page, `/api/v1/journal-entries/${plain}/post`, {})).status()).toBe(200);
  return { receivables, amal, sold, plain };
}

test('review: the parties in the books', async ({ page }, info) => {
  await register(page, emailOf('review', 'owner'));
  await newFiscalYear(page);
  const { receivables, amal, sold, plain } = await books(page);
  const phone = info.project.name.startsWith('390');

  // S2-06: the picker shows on the control account's line only, and lists its parties.
  await page.goto('/journal-entries/new');
  const cell = (label: string, line: number) => page.getByRole('combobox', { name: new RegExp(`^${label}، السطر ${line}`) });
  await cell('الحساب', 1).fill('ذمم العملاء');
  await page.getByRole('option', { name: /ذمم/ }).first().click();
  await cell('الحساب', 2).fill('المبيعات');
  await page.getByRole('option').first().click();
  await expect(cell('العميل / المورد', 1)).toBeVisible();
  await expect(cell('العميل / المورد', 2)).toHaveCount(0);
  // At 1280 with the sidebar open, line 1's account, partner and both amounts show with no sideways scroll.
  if (!phone) {
    const seen = (await page.locator('div.overflow-x-auto', { has: page.getByRole('table', { name: 'سطور القيد' }) }).boundingBox())!;
    for (const box of [cell('الحساب', 1), cell('العميل / المورد', 1), ...['مدين', 'دائن'].map((side) => page.getByRole('cell').filter({ has: page.getByRole('textbox', { name: `${side}، السطر 1` }) }))]) {
      const at = (await box.boundingBox())!;
      expect(at.x).toBeGreaterThanOrEqual(seen.x);
      expect(at.x + at.width).toBeLessThanOrEqual(seen.x + seen.width);
    }
  }
  await shoot(page, info, 'form');
  await page.getByRole('textbox', { name: 'مدين، السطر 1' }).fill('750');
  await page.getByRole('textbox', { name: 'دائن، السطر 2' }).fill('750');
  await page.getByRole('textbox', { name: 'البيان', exact: true }).fill('فاتورة بلا عميل');
  await page.getByRole('button', { name: 'ترحيل' }).filter({ visible: true }).first().click();
  await expect(cell('العميل / المورد', 1)).toHaveAttribute('aria-invalid', 'true');
  await shoot(page, info, 'form-refused');
  await cell('العميل / المورد', 1).click();
  await expect(page.getByRole('option', { name: /مخبز السلام/ })).toBeVisible();
  await shoot(page, info, 'form-parties');

  // S2-07.
  await page.goto(`/journal-entries/${sold}`);
  await expect(page.getByText('شركة الأمل للمواد الغذائية').filter({ visible: true }).first()).toBeVisible();
  await shoot(page, info, 'view');

  // S2-05 and S2-09 for one party (every branch: the entries above name none).
  await page.goto(`/journal-entries?filter[branch_id]=&filter[partner_id]=${amal}`);
  await expect(page.getByText('دفعة على الحساب').filter({ visible: true }).first()).toBeVisible();
  await expect(page.getByText('فاتورة خبز').filter({ visible: true })).toHaveCount(0);
  await shoot(page, info, 'list');
  await page.goto(`/reports/general-ledger?account_id=${receivables}&date_from=2026-03-01&date_to=2026-03-31&partner_id=${amal}`);
  await expect(page.getByRole('group', { name: 'أرصدة الحساب' })).toContainText('1,850.00');
  if (!phone) await expect(page.getByRole('combobox', { name: /^العميل \/ المورد/ })).toHaveValue('شركة الأمل للمواد الغذائية');
  await shoot(page, info, 'ledger');
  if (phone) {
    await page.getByRole('button', { name: 'تصفية' }).click();
    await expect(page.getByRole('dialog', { name: 'تصفية' }).getByRole('combobox', { name: /^العميل \/ المورد/ })).toHaveValue('شركة الأمل للمواد الغذائية');
    await shoot(page, info, 'ledger-sheet');
  }

  // S1-12's default taxes: the seeded one, then its list.
  await page.goto('/settings/defaults');
  const tax = page.getByRole('combobox', { name: /^ضريبة المبيعات الافتراضية/ });
  await expect(tax).toHaveValue(/16/);
  await shoot(page, info, 'defaults');
  await tax.click();
  await expect(page.getByRole('option').first()).toBeVisible();
  await shoot(page, info, 'defaults-taxes');

  // Paper is the same at every width: the first page of each, once.
  if (info.project.name !== '1280') return;
  const folder = `${OUT}/${process.env.REVIEW_STEP}`;
  mkdirSync(folder, { recursive: true });
  const paper = (name: string, body: Buffer) => {
    writeFileSync(`${folder}/${name}.pdf`, body);
    execFileSync('pdftoppm', ['-png', '-r', '90', '-f', '1', '-l', '1', '-singlefile', `${folder}/${name}.pdf`, `${folder}/${name}-1280`]);
  };
  for (const [name, id] of [['pdf', sold], ['pdf-no-party', plain]] as const) {
    const pdf = await get(page, `/api/v1/journal-entries/${id}/export?format=pdf`);
    expect(pdf.status()).toBe(200);
    paper(name, await pdf.body());
  }
  await page.goto(`/journal-entries/${sold}/print`);
  await expect(page.getByText('شركة الأمل للمواد الغذائية').first()).toBeVisible();
  const printed = await page.pdf({ preferCSSPageSize: true, printBackground: true });
  // One upright page (on its long side the signature lines fall on a second one).
  const boxes = [...printed.toString('latin1').matchAll(/\/MediaBox\s*\[\s*0\s+0\s+([\d.]+)\s+([\d.]+)\s*\]/g)].map((m) => Number(m[1]) < Number(m[2]));
  expect(boxes).toEqual([true]);
  paper('print', printed);
});

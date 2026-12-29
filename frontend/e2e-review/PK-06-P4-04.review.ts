import { expect, test, type Page } from '@playwright/test';
import { resetBackend } from '../e2e/support/backend';
import { emailOf, get, newFiscalYear, post, register } from '../e2e/support/page';
import { shoot } from './shoot';

// S3-04 Cash boxes and bank accounts against the real backend: ledgers made through S2-02's API, two
// boxes and two banks through PK-06-P3-05's, balances from posted manual entries, then the empty list,
// the list with its strip, the dialog of a new bank, the edit of a used box, the switch-off question
// and an empty search.
test.beforeAll(() => resetBackend());

type Account = { id: number; code: string; type: string; is_group: boolean; system_key: string | null };

async function setUp(page: Page) {
  const currencies = (await (await get(page, '/api/v1/currencies')).json()).data as { id: number; code: string }[];
  const currencyOf = (code: string) => currencies.find((c) => c.code === code)!.id;
  const branch = ((await (await get(page, '/api/v1/branches')).json()).data as { id: number }[])[0]!.id;
  const accounts = (await (await get(page, '/api/v1/accounts?per_page=100')).json()).data as Account[];
  const group = accounts.find((a) => a.is_group && a.type === 'asset')!;
  const capital = accounts.find((a) => a.type === 'equity' && !a.is_group)!.id;
  const rent = accounts.find((a) => a.type === 'expense' && !a.is_group)!.id;
  const create = async (path: string, body: Record<string, unknown>) => {
    const answer = await post(page, path, body);
    expect(answer.status(), await answer.text()).toBe(201);
    return (await answer.json()).data.id as number;
  };
  const ledger = (code: string, name_ar: string, currency: string) =>
    create('/api/v1/accounts', { parent_id: group.id, type: 'asset', code, name_ar, is_group: false, normal_balance: 'debit', currency_id: currencyOf(currency) });
  const box = (body: Record<string, unknown>, currency: string) => create('/api/v1/cash-accounts', { currency_id: currencyOf(currency), ...body });
  const book = async (date: string, description: string, currency: string, debit: number, credit: number, amount: string, rate?: string) => {
    const line = (account_id: number, side: string) => ({ account_id, currency_id: currencyOf(currency), debit: null, credit: null, [side]: amount, ...(rate && { exchange_rate: rate }) });
    const id = await create('/api/v1/journal-entries', { entry_date: date, description, lines: [line(debit, 'debit'), line(credit, 'credit')] });
    const posted = await post(page, `/api/v1/journal-entries/${id}/post`, {});
    expect(posted.status(), await posted.text()).toBe(200);
  };

  const main = await ledger('1191', 'صندوق المكتب', 'ILS');
  const show = await ledger('1192', 'صندوق معرض البيرة', 'JOD');
  const palestine = await ledger('1193', 'بنك فلسطين جاري', 'ILS');
  const quds = await ledger('1194', 'بنك القدس دولار', 'USD');
  await ledger('1195', 'صندوق المستودع', 'ILS');
  await box({ type: 'cash', name: 'الصندوق الرئيسي', branch_id: branch, account_id: main }, 'ILS');
  await box({ type: 'cash', name: 'صندوق المعرض', account_id: show }, 'JOD');
  await box({ type: 'bank', name: 'بنك فلسطين، الحساب الجاري', branch_id: branch, account_id: palestine, bank_name: 'بنك فلسطين', bank_branch: 'رام الله', account_number: '0451-330-1200', iban: 'PS92PALS000000000400123456702' }, 'ILS');
  await box({ type: 'bank', name: 'بنك القدس دولار', account_id: quds, bank_name: 'بنك القدس', account_number: '77-201455' }, 'USD');
  await book('2026-03-01', 'رأس المال في الصندوق', 'ILS', main, capital, '18500.00');
  await book('2026-03-02', 'إيداع في البنك', 'ILS', palestine, main, '15000.00');
  await book('2026-03-05', 'إيجار آذار', 'ILS', rent, palestine, '16240.75');
  await book('2026-03-06', 'إيداع دولار', 'USD', quds, capital, '2300.00', '3.70500000');
}

test('review: S3-04 cash accounts', async ({ page }, info) => {
  await register(page, emailOf('review', 'owner'));
  await newFiscalYear(page);

  await page.goto('/cash-accounts');
  await expect(page.getByText('لا صناديق ولا حسابات بنكية بعد')).toBeVisible();
  await shoot(page, info, 'empty');

  await setUp(page);
  // Every branch: the owner's list opens on their own, and two of the four have none.
  await page.goto('/cash-accounts?filter[is_active]=1&filter[branch_id]=');
  await expect(page.getByRole('heading', { level: 1, name: 'الصناديق والحسابات البنكية' })).toBeVisible();
  await expect(page.getByText('الصندوق الرئيسي').filter({ visible: true }).first()).toBeVisible();
  await expect(page.getByRole('group', { name: 'إحصاءات القائمة' })).toBeVisible();
  await shoot(page, info, 'list');

  await page.getByRole('button', { name: 'صندوق أو حساب بنكي جديد' }).first().click();
  const dialog = page.getByRole('dialog', { name: 'صندوق أو حساب بنكي جديد' });
  await expect(dialog.getByRole('combobox', { name: 'العملة' })).toContainText('ILS');
  await shoot(page, info, 'new');
  await dialog.getByRole('combobox', { name: 'النوع' }).click();
  await page.getByRole('option', { name: 'حساب بنكي' }).click();
  await dialog.getByRole('combobox', { name: 'الحساب في الشجرة' }).click();
  await page.getByRole('option', { name: /صندوق المستودع/ }).click();
  await shoot(page, info, 'new-bank');
  // Taller than the screen: the dialog scrolls whole, from its title to its buttons.
  await dialog.getByRole('heading').scrollIntoViewIfNeeded();
  await expect(dialog.getByRole('heading')).toBeInViewport({ ratio: 1 });
  await dialog.getByRole('button', { name: 'حفظ' }).scrollIntoViewIfNeeded();
  await expect(dialog.getByRole('button', { name: 'حفظ' })).toBeInViewport({ ratio: 1 });
  await dialog.getByLabel('IBAN').scrollIntoViewIfNeeded();
  await dialog.getByLabel('IBAN').fill('PS92-PALS');
  await dialog.getByRole('button', { name: 'حفظ' }).click();
  await expect(dialog.getByText('أحرف إنجليزية وأرقام فقط')).toBeVisible();
  await shoot(page, info, 'refused');

  await page.goto('/cash-accounts');
  await page.getByText('الصندوق الرئيسي').filter({ visible: true }).first().click();
  await expect(page.getByRole('dialog', { name: 'تعديل صندوق أو حساب بنكي' }).getByText(/عليه حركات/)).toBeVisible();
  await shoot(page, info, 'edit-used');
  await page.keyboard.press('Escape');

  await page.getByRole('button', { name: /^إجراءات/ }).filter({ visible: true }).first().click();
  await page.getByRole('menuitem', { name: 'تعطيل' }).click();
  await expect(page.getByRole('alertdialog')).toBeVisible();
  await shoot(page, info, 'deactivate');
  // While it closes (an animation jsdom does not have) the question keeps its words, and its row gets the focus.
  const title = await page.getByRole('alertdialog').getByRole('heading').textContent();
  await page.getByRole('alertdialog').evaluate((dialog) => {
    const seen = new Set<string>();
    Object.assign(window, { seen });
    new MutationObserver(() => seen.add(dialog.querySelector('h2')?.textContent ?? '')).observe(dialog, { subtree: true, childList: true, characterData: true, attributes: true });
  });
  await page.getByRole('button', { name: 'إلغاء' }).click();
  await expect(page.getByRole('alertdialog')).toHaveCount(0);
  expect(await page.evaluate(() => [...(window as unknown as { seen: Set<string> }).seen])).toEqual([title]);

  await page.goto('/cash-accounts?filter[is_active]=1&filter[branch_id]=&search=zzz');
  await expect(page.getByText('لا نتائج بهذا البحث')).toBeVisible();
  await shoot(page, info, 'no-match');
});

import { expect, test, type Locator, type Page } from '@playwright/test';
import { resetBackend } from './support/backend';
import { emailOf, expectArabicPage, expectNoHorizontalScroll, field, get, newBrowser, newFiscalYear, register } from './support/page';

// PK-05-P6-06: F6 from the journal entry to the period lock (docs/tests.md section 8) in a browser
// against the real backend. The company registers and its year 2026 is created; S2-08 takes a cost
// center; S2-06 writes an entry dated 15/01/2026 with an ILS line on the cash box (under the cost center)
// and a USD line on sales at a rate typed by hand, shows the base amounts and the totals the server's
// preview answered, saves it unbalanced and has its post refused (R-01); then `=` on a third line
// balances it and it posts as JV-2026-00001 on S2-07; the cash box's line opens S2-09 with its running
// balance; the entry is reversed on its own date and the ledger shows both lines cancel; S2-04 locks
// January and a new entry dated in it is refused (R-03, at its first save). The five tests are one flow
// on one company, in order (serial), so a project registers once.

test.describe.configure({ mode: 'serial' });

const DATE = '15/01/2026';
const CENTER = { code: 'CC-01', name: 'فرع رام الله' };
const CASH = 'الصندوق الرئيسي';

let page: Page;

const isPhone = () => test.info().project.name === 'phone';

test.beforeAll(async ({ browser }) => {
  resetBackend();
  page = await newBrowser(browser);
  await register(page, emailOf('journal', 'owner'));
  await newFiscalYear(page);
});

test.afterAll(async () => {
  // `page` is unset when beforeAll failed before it: its own error is the one to read.
  await page?.context().close();
});

/** The body rows of a named table, or the items of the named list that stands for it on a phone. */
function listOf(scope: Page | Locator, name: string) {
  // Both are drawn, one hidden by the width (display: none), which getByRole leaves out.
  return scope.getByRole('table', { name }).locator('tbody').getByRole('row').or(scope.getByRole('list', { name }).getByRole('listitem'));
}

/** The lines of S2-06: the table's rows, or the phone's cards. */
const formLine = (n: number) => listOf(page, 'سطور القيد').nth(n - 1);

/** A cell of S2-06's lines by its header and line number (LinesEditor's `lines.cell`). */
function cell(header: string, n: number) {
  return page.getByRole('textbox', { name: `${header}، السطر ${n}`, exact: true });
}

/** An answer of the API to this browser, waited for while `act` runs. */
async function answer(method: string, path: string | RegExp, act: () => Promise<unknown>) {
  const response = page.waitForResponse((r) => {
    const pathname = new URL(r.url()).pathname;
    return r.request().method() === method && (typeof path === 'string' ? pathname === path : path.test(pathname));
  });
  await act();
  return response;
}

/** The account picker of line n: typed, then the option of that code picked. */
async function pickAccount(n: number, code: string) {
  await page.getByRole('combobox', { name: `الحساب، السطر ${n}`, exact: true }).fill(code);
  await page.getByRole('option', { name: new RegExp(code) }).click();
}

type Totals = { total_debit: string; total_credit: string; difference: string; balanced: boolean };

/**
 * The server's preview (S2-06 asks 400 ms after a change) that answers these totals, while `act` runs.
 * Matched on its answer, so a preview of the lines as they were before `act` is never taken for it.
 */
async function previewOf(totals: Totals, act: () => Promise<unknown>) {
  const response = page.waitForResponse(async (r) => {
    if (r.request().method() !== 'POST' || new URL(r.url()).pathname !== '/api/v1/journal-entries/preview' || r.status() !== 200) return false;
    const { data } = (await r.json()) as { data: Totals };
    return data.total_debit === totals.total_debit && data.total_credit === totals.total_credit && data.difference === totals.difference && data.balanced === totals.balanced;
  });
  await act();
  await response;
}

/** S2-09's lines of the cash box on the 15th, as the API answers them. */
async function ledgerLines(accountId: string | null) {
  const answered = await get(page, `/api/v1/reports/general-ledger?filter[account_id]=${accountId}&filter[date_from]=2026-01-15&filter[date_to]=2026-01-15`);
  expect(answered.status()).toBe(200);
  const { data } = (await answered.json()) as { data: { number: string; base_debit: string; base_credit: string; balance: string; balance_side: string | null }[] };
  return data.map((line) => [line.number, line.base_debit, line.base_credit, line.balance, line.balance_side]);
}

/** The dialog of "ترحيل" (S2-06 part 3), confirmed; answers the post's response. */
async function confirmPost() {
  const confirm = page.getByRole('alertdialog', { name: 'ترحيل القيد' });
  await expect(confirm).toBeVisible();
  return answer('POST', /^\/api\/v1\/journal-entries\/\d+\/post$/, () => confirm.getByRole('button', { name: 'ترحيل', exact: true }).click());
}

test('an unbalanced entry is refused on posting', async () => {
  // S2-08 (the Does line's first step): the cost center the cash line names.
  await page.goto('/cost-centers');
  await expect(page.getByRole('heading', { level: 1, name: 'مراكز التكلفة' })).toBeVisible();
  await expectArabicPage(page);
  await page.getByRole('button', { name: 'مركز تكلفة جديد' }).first().click();
  const dialog = page.getByRole('dialog', { name: 'مركز تكلفة جديد' });
  await dialog.getByRole('textbox', { name: 'الرمز', exact: true }).fill(CENTER.code);
  await dialog.getByRole('textbox', { name: 'الاسم', exact: true }).fill(CENTER.name);
  const added = await answer('POST', '/api/v1/cost-centers', () => dialog.getByRole('button', { name: 'حفظ', exact: true }).click());
  expect(added.status()).toBe(201);
  await expect(page.getByText('تمت إضافة مركز التكلفة').first()).toBeVisible();
  await expect(listOf(page, 'مراكز التكلفة').filter({ hasText: CENTER.name })).toContainText(CENTER.code);

  // S2-05's "قيد جديد" opens S2-06.
  await page.goto('/journal-entries');
  await page.getByRole('link', { name: 'قيد جديد' }).first().click();
  await expect(page).toHaveURL(/\/journal-entries\/new$/);
  await expect(page.getByRole('heading', { level: 1, name: 'قيد يومية جديد' })).toBeVisible();
  await page.getByRole('textbox', { name: /^التاريخ/ }).fill(DATE);
  await field(page, 'البيان').fill('بيع نقدي بالشيكل والدولار');

  // Line 1: the cash box, ILS (the base), debit 500.00, under the cost center.
  await pickAccount(1, '1101');
  await page.getByRole('combobox', { name: 'مركز التكلفة، السطر 1', exact: true }).fill(CENTER.code);
  await page.getByRole('option', { name: new RegExp(CENTER.name) }).click();
  await cell('مدين', 1).fill('500');

  // Line 2: sales in USD at a rate typed (the company has no USD rate), credit 100.00.
  await pickAccount(2, '4101');
  await page.getByRole('combobox', { name: 'العملة، السطر 2', exact: true }).click();
  await page.getByRole('option', { name: 'USD', exact: true }).click();
  await expect(cell('سعر الصرف', 2)).toHaveValue('');
  await cell('سعر الصرف', 2).fill('3.70');
  // The base amounts and the totals are the server's: 100.00 × 3.70 = 370.00, a difference of 130.00.
  await previewOf({ total_debit: '500.0000', total_credit: '370.0000', difference: '130.0000', balanced: false }, () => cell('دائن', 2).fill('100'));
  await expect(formLine(1)).toContainText('500.00');
  await expect(formLine(2)).toContainText('370.00');
  const totals = page.getByRole('group', { name: 'مجاميع القيد' });
  await expect(totals).toContainText('500.00');
  await expect(totals).toContainText('370.00');
  await expect(totals).toContainText('130.00');
  await expect(totals).toContainText('غير متوازن');
  await expectNoHorizontalScroll(page);

  // A draft may be unbalanced (V-11): saved, on its edit route.
  const saved = await answer('POST', '/api/v1/journal-entries', () => page.getByRole('button', { name: 'حفظ كمسودة' }).click());
  expect(saved.status()).toBe(201);
  await expect(page.getByText('تم حفظ المسودة').first()).toBeVisible();
  await expect(page).toHaveURL(/\/journal-entries\/\d+\/edit$/);

  // Its post is refused (R-01) and it stays a draft, on its form.
  await page.getByRole('button', { name: 'ترحيل', exact: true }).click();
  const refused = await confirmPost();
  expect(refused.status()).toBe(422);
  expect(((await refused.json()) as { code: string }).code).toBe('entry_unbalanced');
  await expect(page.getByText('القيد غير متوازن: مجموع المدين لا يساوي مجموع الدائن').first()).toBeVisible();
  await expect(page).toHaveURL(/\/journal-entries\/\d+\/edit$/);
  await expect(page.getByRole('heading', { level: 1, name: 'قيد يومية', exact: true })).toBeVisible();
});

test('F6 posts a balanced entry and lands on its view', async () => {
  // `=` on a third line, ILS, credit: the preview's difference, 130.00; then the entry balances.
  // `=` waits for a preview of the three lines (LinesEditor takes it only when the preview answers the
  // lines as they are now), so the line is added and its account picked while that preview is awaited.
  await previewOf({ total_debit: '500.0000', total_credit: '370.0000', difference: '130.0000', balanced: false }, async () => {
    await page.getByRole('button', { name: 'إضافة سطر' }).click();
    await pickAccount(3, '4102');
  });
  await previewOf({ total_debit: '500.0000', total_credit: '500.0000', difference: '0.0000', balanced: true }, async () => {
    await cell('دائن', 3).focus();
    await page.keyboard.press('=');
    await expect(cell('دائن', 3)).toHaveValue('130.00');
  });
  await expect(page.getByRole('group', { name: 'مجاميع القيد' })).not.toContainText('غير متوازن');

  // "ترحيل" saves the change, asks, posts, and lands on S2-07 with the number.
  const updated = await answer('PUT', /^\/api\/v1\/journal-entries\/\d+$/, () => page.getByRole('button', { name: 'ترحيل', exact: true }).click());
  expect(updated.status()).toBe(200);
  const posted = await confirmPost();
  expect(posted.status()).toBe(200);
  expect(((await posted.json()) as { data: { number: string } }).data.number).toBe('JV-2026-00001');
  await expect(page).toHaveURL(/\/journal-entries\/\d+$/);
  await expect(page.getByRole('heading', { level: 1, name: 'قيد يومية JV-2026-00001' })).toBeVisible();
  await expect(page.getByText('تم ترحيل القيد JV-2026-00001').first()).toBeVisible();
  const lines = listOf(page, 'سطور القيد');
  await expect(lines).toHaveCount(3);
  await expect(lines.nth(0)).toContainText(CENTER.name);
  await expect(lines.nth(1)).toContainText('370.00');
  await expect(lines.nth(2)).toContainText('130.00');
  await expectNoHorizontalScroll(page);
});

/** S2-09's lines: the opening row, the entry's lines and the closing row. */
const ledger = () => listOf(page, 'حركات الحساب');
/** S2-07 of JV-2026-00001, kept by the ledger test for the reversal. */
let entryUrl = '';
/** The ledger's line of an entry, by its number exactly (a reversal's description names the entry it reverses). */
const entryRow = (number: string) => ledger().filter({ has: page.getByText(number, { exact: true }) });

test('the ledger shows the running balance', async () => {
  // The cash box's line opens its ledger for the entry's date.
  entryUrl = page.url();
  const opened = await answer('GET', '/api/v1/reports/general-ledger', () =>
    listOf(page, 'سطور القيد')
      .nth(0)
      .getByRole('link', { name: new RegExp(CASH) })
      .click(),
  );
  expect(opened.status()).toBe(200);
  await expect(page).toHaveURL(/\/reports\/general-ledger\?account_id=\d+&date_from=2026-01-15&date_to=2026-01-15$/);
  await expect(page.getByRole('heading', { level: 1, name: 'دفتر الأستاذ' })).toBeVisible();
  await expectArabicPage(page);

  expect(await ledgerLines(new URL(page.url()).searchParams.get('account_id'))).toEqual([['JV-2026-00001', '500.0000', '0.0000', '500.0000', 'debit']]);

  // On the screen: the opening row at zero, the line with its debit and balance, the closing row.
  await expect(ledger()).toHaveCount(3);
  await expect(ledger().nth(0)).toContainText('رصيد افتتاحي');
  await expect(ledger().nth(0).getByText('0.00', { exact: true })).toBeVisible();
  // The phone's card shows the date, number, description, amount and balance; the cost center is in the table.
  if (!isPhone()) await expect(entryRow('JV-2026-00001')).toContainText(CENTER.name);
  await expect(entryRow('JV-2026-00001')).toContainText('500.00');
  // The balance's side; the phone's card labels its amount "مدين" whatever the side, so it is read in the table.
  if (!isPhone()) await expect(entryRow('JV-2026-00001').getByRole('cell', { name: 'مدين', exact: true })).toBeVisible();
  await expect(ledger().nth(2)).toContainText('رصيد ختامي');
  await expect(ledger().nth(2)).toContainText('500.00');
  const strip = page.getByRole('group', { name: 'أرصدة الحساب' });
  await expect(strip).toContainText('الرصيد الختامي');
  await expect(strip).toContainText('500.00');
  await expectNoHorizontalScroll(page);
});

test('a reversal cancels in the ledger', async () => {
  await page.goto(entryUrl);
  await expect(page.getByRole('heading', { level: 1, name: 'قيد يومية JV-2026-00001' })).toBeVisible();
  await page.getByRole('button', { name: 'عكس القيد' }).click();
  const dialog = page.getByRole('dialog', { name: 'عكس القيد' });
  // On the entry's own date, whatever today is, so the reversal falls in January before it is locked.
  const date = dialog.getByRole('textbox', { name: /^تاريخ القيد العاكس/ });
  await date.fill(DATE);
  await expect(dialog.getByRole('textbox', { name: /^البيان/ })).toHaveValue('عكس القيد JV-2026-00001');
  const reversed = await answer('POST', /^\/api\/v1\/journal-entries\/\d+\/reverse$/, () => dialog.getByRole('button', { name: 'عكس', exact: true }).click());
  expect(reversed.status()).toBe(201);
  expect(((await reversed.json()) as { data: { number: string } }).data.number).toBe('JV-2026-00002');

  // S2-07 of the reversal, with its banner back to the entry.
  await expect(page.getByRole('heading', { level: 1, name: 'قيد يومية JV-2026-00002' })).toBeVisible();
  await expect(page.getByText('هذا القيد يعكس القيد')).toBeVisible();
  await expect(page.getByRole('link', { name: 'JV-2026-00001' })).toBeVisible();

  // The cash box's ledger of that day: 500.00 in, 500.00 out, the balance back to zero.
  const opened = await answer('GET', '/api/v1/reports/general-ledger', () =>
    listOf(page, 'سطور القيد')
      .filter({ hasText: CASH })
      .getByRole('link', { name: new RegExp(CASH) })
      .click(),
  );
  expect(opened.status()).toBe(200);
  expect(await ledgerLines(new URL(page.url()).searchParams.get('account_id'))).toEqual([
    ['JV-2026-00001', '500.0000', '0.0000', '500.0000', 'debit'],
    ['JV-2026-00002', '0.0000', '500.0000', '0.0000', null],
  ]);
  await expect(ledger()).toHaveCount(4);
  await expect(entryRow('JV-2026-00001')).toContainText('500.00');
  await expect(entryRow('JV-2026-00002')).toContainText('عكس القيد JV-2026-00001');
  await expect(entryRow('JV-2026-00002')).toContainText('500.00');
  // Its running balance, exactly 0.00 (not the 0.00 inside 500.00).
  await expect(entryRow('JV-2026-00002').getByText('0.00', { exact: true })).toBeVisible();
  await expect(ledger().nth(3)).toContainText('رصيد ختامي');
  await expect(ledger().nth(3).getByText('0.00', { exact: true })).toBeVisible();
  await expect(ledger().nth(3)).not.toContainText('500.00');
  await expectNoHorizontalScroll(page);
});

test('a locked period refuses a new entry', async () => {
  // S2-04: January locked from its row's menu.
  await page.goto('/fiscal-years');
  await expect(page.getByRole('heading', { level: 1, name: 'السنوات المالية والفترات' })).toBeVisible();
  await listOf(page, 'السنوات المالية').filter({ hasText: '2026' }).click();
  await expect(page).toHaveURL(/\/fiscal-years\/\d+$/);
  await page.getByRole('button', { name: 'إجراءات 1', exact: true }).click();
  await page.getByRole('menu').getByRole('menuitem', { name: 'إقفال', exact: true }).click();
  const confirm = page.getByRole('alertdialog');
  const locked = await answer('POST', /^\/api\/v1\/periods\/\d+\/lock$/, () => confirm.getByRole('button', { name: 'إقفال', exact: true }).click());
  expect(locked.status()).toBe(200);
  await expect(listOf(page, 'الفترات').nth(0)).toContainText('مقفلة');

  // A new balanced entry dated in January: refused at its first save, before any post (R-03: the date is
  // checked when a draft is saved), beside the date and in the message area; nothing is written.
  await page.goto('/journal-entries/new');
  await expect(page.getByRole('heading', { level: 1, name: 'قيد يومية جديد' })).toBeVisible();
  await page.getByRole('textbox', { name: /^التاريخ/ }).fill('20/01/2026');
  await field(page, 'البيان').fill('قيد في فترة مقفلة');
  await pickAccount(1, '1101');
  await cell('مدين', 1).fill('50');
  await pickAccount(2, '4102');
  await previewOf({ total_debit: '50.0000', total_credit: '50.0000', difference: '0.0000', balanced: true }, () => cell('دائن', 2).fill('50'));
  const refused = await answer('POST', '/api/v1/journal-entries', () => page.getByRole('button', { name: 'ترحيل', exact: true }).click());
  expect(refused.status()).toBe(409);
  const body = (await refused.json()) as { code: string; errors: Record<string, string[]> };
  expect(body.code).toBe('period_locked');
  expect(Object.keys(body.errors)).toContain('entry_date');
  await expect(page.getByText('الفترة مقفلة ولا تقبل أي حركة بهذا التاريخ').first()).toBeVisible();
  await expect(page.getByRole('textbox', { name: /^التاريخ/ })).toHaveAttribute('aria-invalid', 'true');
  await expect(page).toHaveURL(/\/journal-entries\/new$/);
  await expectNoHorizontalScroll(page);

  // Nothing was written: the company holds the entry and its reversal, and no draft of the 20th.
  const list = await get(page, '/api/v1/journal-entries');
  const entries = ((await list.json()) as { data: { number: string | null; entry_date: string }[] }).data;
  expect(entries.map((entry) => [entry.number, entry.entry_date]).sort()).toEqual([
    ['JV-2026-00001', '2026-01-15'],
    ['JV-2026-00002', '2026-01-15'],
  ]);
});

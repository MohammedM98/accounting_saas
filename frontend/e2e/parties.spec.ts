import { expect, test, type Locator, type Page } from '@playwright/test';
import { clearLimits, resetBackend } from './support/backend';
import { emailOf, expectArabicPage, expectNoHorizontalScroll, field, listOf, newBrowser, newFiscalYear, register, sidebar } from './support/page';

// PK-06-P6-04: the setup before F3 and F4 (docs/tests.md section 8) in a browser against the real backend.
// A new company limits 1101 to ILS and adds 1111 in USD (S2-02), and puts a cash box and a bank on them
// (S3-04); adds a customer with a credit limit and a supplier (S3-02), and reads its default tax (S3-03);
// writes an entry on the receivables, which waits for its customer (S2-06, V-15); reads the customer's
// balance over its limit (S3-01); and cannot pay out of the box more than it holds (V-29). The five
// tests are one flow on one company, in order (serial), so a project registers once.

test.describe.configure({ mode: 'serial' });

const BOX = 'الصندوق الرئيسي';
const BANK = 'بنك فلسطين';
const CUSTOMER = 'شركة النور';
const SUPPLIER = 'مطبعة الأمل';
const DATE = '10/03/2026';

let page: Page;

const isPhone = () => test.info().project.name === 'phone';

test.beforeAll(async ({ browser }) => {
  resetBackend();
  page = await newBrowser(browser);
  await register(page, emailOf('parties', 'owner'));
  await said('تم إنشاء الشركة');
  await newFiscalYear(page);
});

// The whole flow is more than the 120 calls a minute one user has (SB-05), in half a minute.
test.beforeEach(() => clearLimits());

test.afterAll(async () => {
  // `page` is unset when beforeAll failed before it: its own error is the one to read.
  await page?.context().close();
});

/** The toast of an action, read and closed: on a phone it lies over the button of the sidebar for its five seconds. */
async function said(message: string) {
  const toast = page.getByRole('region', { name: /^الإشعارات/ }).locator('ol > *').filter({ has: page.getByText(message, { exact: true }) });
  await expect(toast).toBeVisible();
  await toast.getByRole('button', { name: 'إغلاق' }).click();
  await expect(toast).toHaveCount(0);
}

/** A form's or a dialog's "حفظ", then the toast that says it was. */
async function save(scope: Page | Locator, message: string) {
  await scope.getByRole('button', { name: 'حفظ', exact: true }).click();
  await said(message);
}

/** An option of an open list. */
const option = (name: string | RegExp) => page.getByRole('option', { name });

/** A select, opened, then its option. */
async function choose(scope: Page | Locator, label: string, name: string | RegExp) {
  await scope.getByRole('combobox', { name: label, exact: true }).click();
  await option(name).click();
}

/** A searched picker: typed, then the option of that code. */
async function pick(scope: Page | Locator, label: string, code: string) {
  await scope.getByRole('combobox', { name: label, exact: true }).fill(code);
  await option(new RegExp(code)).click();
}

/** A screen, from the sidebar as a user opens it (`page.goto` would load the whole app again, and hide what one screen leaves to the next). */
async function open(item: string) {
  await (await sidebar(page)).getByRole('link', { name: item, exact: true }).click();
  await expect(page.getByRole('heading', { level: 1, name: item })).toBeVisible();
}

/** The one row (or card) shows each of these texts, whole. */
async function expectRow(row: Locator, texts: string[]) {
  await expect(row).toHaveCount(1);
  for (const text of texts) await expect(row.getByText(text, { exact: true }).filter({ visible: true }).first()).toBeVisible();
}

/** S2-01 searched for an account, then an item of its row's menu. */
async function accountMenu(code: string, item: string) {
  await open('شجرة الحسابات');
  await page.getByRole('searchbox', { name: 'ابحث بالرمز أو الاسم' }).fill(code);
  // The search's one match, not the row of the tree before it.
  const row = listOf(page, 'شجرة الحسابات');
  await expect(row).toHaveCount(1);
  await expect(row).toContainText(code);
  await row.getByRole('button', { name: /إجراءات/ }).click();
  await page.getByRole('menuitem', { name: item }).click();
}

/** S2-02 saved: back on S2-01 with the account marked in its place. */
async function saveAccount(name: string, message: string) {
  await save(page, message);
  await expect(page.locator('[data-marked]:visible')).toContainText(name);
}

/** S2-06's box of a line. */
const partner = (n: number) => page.getByRole('combobox', { name: `العميل / المورد، السطر ${n}`, exact: true });
const amount = (side: 'مدين' | 'دائن', n: number) => page.getByRole('textbox', { name: `${side}، السطر ${n}`, exact: true });

/** S2-06 on a new entry of two lines: `debit` and `credit` are the accounts, of one amount. */
async function writeEntry(date: string, description: string, debit: string, credit: string, value: string) {
  await open('القيود اليومية');
  await page.getByRole('link', { name: 'قيد جديد' }).first().click();
  await page.getByRole('textbox', { name: /^التاريخ/ }).fill(date);
  await field(page, 'البيان').fill(description);
  await pick(page, 'الحساب، السطر 1', debit);
  await amount('مدين', 1).fill(value);
  await pick(page, 'الحساب، السطر 2', credit);
  await amount('دائن', 2).fill(value);
}

/** "ترحيل" of S2-06, which saves the draft and asks, then its dialog's. */
async function post() {
  await page.getByRole('button', { name: 'ترحيل', exact: true }).click();
  await page.getByRole('alertdialog', { name: 'ترحيل القيد' }).getByRole('button', { name: 'ترحيل', exact: true }).click();
}

/** Posted: S2-07 of the entry, by its number. */
async function expectPosted(number: string) {
  await expect(page.getByRole('heading', { level: 1, name: `قيد يومية ${number}` })).toBeVisible();
  await said(`تم ترحيل القيد ${number}`);
}

test('adds a cash box and a bank on their own accounts', async () => {
  // S2-02: 1101 takes ILS while it has no booked line (V-03).
  await accountMenu('1101', 'تعديل');
  await expect(page.getByRole('heading', { level: 1, name: `1101 ${BOX}` })).toBeVisible();
  await choose(page, 'العملة', /^ILS/);
  await saveAccount(BOX, `حُفظ الحساب \u2068${BOX}\u2069`);

  // The bank's own account, in USD, under "البنوك".
  await accountMenu('1110', 'إضافة حساب فرعي');
  await field(page, 'رمز الحساب').fill('1111');
  await field(page, 'اسم الحساب').fill(BANK);
  await choose(page, 'العملة', /^USD/);
  await saveAccount(BANK, `أُضيف الحساب \u2068${BANK}\u2069`);

  // S3-04: the box in ILS, the base currency the dialog proposes.
  await open('الصناديق والحسابات البنكية');
  await expectArabicPage(page);
  const add = page.getByRole('button', { name: 'صندوق أو حساب بنكي جديد' }).first();
  const dialog = page.getByRole('dialog', { name: 'صندوق أو حساب بنكي جديد' });
  await add.click();
  await dialog.getByRole('textbox', { name: 'الاسم', exact: true }).fill(BOX);
  await pick(dialog, 'الحساب في الشجرة', '1101');
  await save(dialog, `أُضيف «${BOX}»`);
  await expect(dialog).toBeHidden();

  // The bank in USD, whose list offers its own account alone: 1101 is the box's now (V-19).
  await add.click();
  await choose(dialog, 'النوع', 'حساب بنكي');
  await dialog.getByRole('textbox', { name: 'الاسم', exact: true }).fill(BANK);
  await dialog.getByRole('combobox', { name: 'الحساب في الشجرة' }).fill('1101');
  await expect(page.getByRole('status').filter({ hasText: '1101' })).toBeVisible();
  await choose(dialog, 'العملة', /USD/);
  await pick(dialog, 'الحساب في الشجرة', '1111');
  await save(dialog, `أُضيف «${BANK}»`);
  await expect(dialog).toBeHidden();

  const rows = listOf(page, 'الصناديق والحسابات البنكية');
  await expect(rows).toHaveCount(2);
  await expectRow(rows.filter({ hasText: BOX }), ['صندوق', 'ILS 0.00', ...(isPhone() ? [] : ['1101'])]);
  await expectRow(rows.filter({ hasText: BANK }), ['حساب بنكي', 'USD 0.00', ...(isPhone() ? [] : ['1111'])]);
  await expectNoHorizontalScroll(page);
});

test('adds a customer and a supplier', async () => {
  await open('العملاء');
  await page.getByRole('link', { name: 'عميل جديد' }).first().click();
  await expect(page.getByRole('heading', { level: 1, name: 'عميل جديد' })).toBeVisible();
  await expectArabicPage(page);
  await field(page, 'الرمز').fill('C-001');
  await field(page, 'الاسم').fill(CUSTOMER);
  await field(page, 'حد الائتمان (ILS)').fill('800');
  await expectNoHorizontalScroll(page);
  await save(page, `أُضيف «${CUSTOMER}»`);
  // The phone's card shows no credit limit.
  await expectRow(listOf(page, 'العملاء'), ['C-001', CUSTOMER, 'عميل', '0.00', ...(isPhone() ? [] : ['800.00'])]);

  await open('الموردون');
  await page.getByRole('link', { name: 'مورد جديد' }).first().click();
  await expect(page.getByRole('heading', { level: 1, name: 'مورد جديد' })).toBeVisible();
  await field(page, 'الرمز').fill('S-001');
  await field(page, 'الاسم').fill(SUPPLIER);
  await save(page, `أُضيف «${SUPPLIER}»`);
  await expectRow(listOf(page, 'الموردون'), ['S-001', SUPPLIER, 'مورد', '0.00']);

  // S3-03: the seeded tax, the default of both kinds of invoice; its accounts and badges are in the table.
  await open('الضرائب');
  await expectRow(listOf(page, 'الضرائب'), ['VAT16', '16.0000%', 'نشط', ...(isPhone() ? [] : ['ضريبة المخرجات', 'ضريبة المدخلات', 'افتراضية للمبيعات', 'افتراضية للمشتريات'])]);
});

test('a control-account line needs its partner', async () => {
  await writeEntry(DATE, 'بيع على الحساب', '1102', '4202', '1000');
  // The box appears on the receivables' line alone.
  await expect(partner(1)).toBeVisible();
  await expect(partner(2)).toHaveCount(0);
  await expectNoHorizontalScroll(page);

  // Refused at its first save, beside the partner, before any question.
  await page.getByRole('button', { name: 'ترحيل', exact: true }).click();
  await expect(partner(1)).toHaveAccessibleDescription('هذا حساب ذمم، فاختر العميل أو المورد');
  await expect(partner(1)).toHaveAttribute('aria-invalid', 'true');
  await expect(page).toHaveURL(/\/journal-entries\/new/);

  // The parties of that account only: the customer, not the supplier.
  await partner(1).click();
  await expect(page.getByRole('option')).toHaveCount(1);
  await option(/C-001/).click();
  await expect(partner(1)).toHaveValue(CUSTOMER);
  await post();
  await expectPosted('JV-2026-00001');
  await expect(listOf(page, 'سطور القيد').nth(0)).toContainText(CUSTOMER);
});

test("the party's balance shows in the list", async () => {
  await open('العملاء');
  await expectRow(listOf(page, 'العملاء'), ['C-001', '1,000.00', 'مدين', ...(isPhone() ? [] : ['800.00', 'تجاوز الحد'])]);
  const strip = page.getByRole('group', { name: 'إحصاءات القائمة' });
  await expect(strip.getByText('1,000.00', { exact: true })).toBeVisible();
  await expectNoHorizontalScroll(page);
  await open('الموردون');
  await expectRow(listOf(page, 'الموردون'), ['S-001', '0.00']);
});

test('a cash box cannot go below zero', async () => {
  await writeEntry(DATE, 'إيداع رأس المال', '1101', '3101', '500');
  await post();
  await expectPosted('JV-2026-00002');

  // 600.00 out of a box that holds 500.00: the post is refused at the top of the form, a draft still.
  await writeEntry('12/03/2026', 'مصروف نقدي', '5205', '1101', '600');
  await post();
  await expect(page.getByRole('alert').filter({ hasText: 'رصيد الصندوق لا يكفي' })).toBeVisible();
  await expect(page).toHaveURL(/\/journal-entries\/\d+\/edit$/);
  await expect(page.getByRole('heading', { level: 1, name: 'قيد يومية', exact: true })).toBeVisible();

  // What the box holds can go out: 400.00 posts, and 100.00 is left.
  await amount('مدين', 1).fill('400');
  await amount('دائن', 2).fill('400');
  await post();
  await expectPosted('JV-2026-00003');
  await open('الصناديق والحسابات البنكية');
  await expectRow(listOf(page, 'الصناديق والحسابات البنكية').filter({ hasText: BOX }), ['ILS 100.00']);
});

/// <reference lib="dom" />
import { expect, test, type Browser, type Locator, type Page } from '@playwright/test';
import { stepAt, totp } from './totp';

// Helpers shared by the specs: fields by name, the page's language, the phone's width, the session,
// the sidebar of S1-06 part 1 with its items, and the steps of F1 and F2 the specs walk again
// (register, add a user, sign in and out, turn two-factor on).

/** A field by its accessible name. */
export function field(page: Page, name: string) {
  return page.getByRole('textbox', { name, exact: true });
}

/** The body rows of a named table, or the items of the named list that stands for it on a phone. */
export function listOf(scope: Page | Locator, name: string) {
  // Both are drawn, one hidden by the width (display: none), which getByRole leaves out.
  return scope.getByRole('table', { name }).locator('tbody').getByRole('row').or(scope.getByRole('list', { name }).getByRole('listitem'));
}

/** A searched picker: typed, then the option of that code. The list is drawn outside `scope`. */
export async function pick(page: Page, label: string, code: string, scope: Page | Locator = page) {
  await scope.getByRole('combobox', { name: label, exact: true }).fill(code);
  await page.getByRole('option', { name: new RegExp(code) }).click();
}

/** A `GET` of the API with the browser's session; the Referer makes the request stateful for Sanctum. */
export function get(page: Page, path: string) {
  return page.request.get(path, { headers: { Accept: 'application/json', Referer: page.url() } });
}

/** A `POST` of the API with the browser's session and its XSRF token (Sanctum's cookie, decoded). */
export async function post(page: Page, path: string, data: unknown) {
  const xsrf = (await page.context().cookies()).find((cookie) => cookie.name === 'XSRF-TOKEN')?.value ?? '';
  return page.request.post(path, { data, headers: { Accept: 'application/json', Referer: page.url(), 'X-XSRF-TOKEN': decodeURIComponent(xsrf) } });
}

/** S2-04's year 2026, with its twelve periods, through the API. */
export async function newFiscalYear(page: Page) {
  const answer = await post(page, '/api/v1/fiscal-years', { name: '2026', start_date: '2026-01-01', end_date: '2026-12-31' });
  expect(answer.status()).toBe(201);
}

/** `GET /api/v1/me` with the browser's session. */
export const me = (page: Page) => get(page, '/api/v1/me');

export async function expectArabicPage(page: Page) {
  await expect(page.locator('html')).toHaveAttribute('lang', 'ar');
  await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
}

/** No horizontal scroll (390 wide on the phone project). */
export async function expectNoHorizontalScroll(page: Page) {
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  expect(overflow).toBeLessThanOrEqual(0);
}

/** The sidebar: on a phone it is the drawer, opened by the top bar's toggle. */
export async function sidebar(page: Page) {
  // A drawer on its way out hides the toggle and still shows its links: wait until it is gone.
  await expect(page.locator('[role="dialog"][data-state="closed"]')).toHaveCount(0);
  const toggle = page.getByRole('button', { name: 'فتح القائمة' });
  if (await toggle.isVisible()) await toggle.click();
  return page.getByRole('navigation', { name: 'القائمة الرئيسية' });
}

/** The home of data entry: the sales invoices (S3-05), opened on the user's branch, which the list writes into the address. */
export const INVOICES_HOME = /\/sales-invoices\?filter%5Bbranch_id%5D=\d+$/;

// The items of S1-06 part 1, section by section.
export const sales = ['فواتير المبيعات', 'مرتجعات المبيعات', 'العملاء'];
export const purchases = ['فواتير المشتريات', 'مرتجعات المشتريات', 'الموردون'];
export const cash = ['السندات', 'الشيكات', 'كشف حساب عميل أو مورد', 'أعمار الديون'];
export const reports = ['كل التقارير', 'ميزان المراجعة', 'قائمة الدخل', 'الميزانية العمومية', 'كشف حساب', 'تقرير الضريبة'];
export const accounting = ['القيود اليومية', 'دفتر الأستاذ', 'شجرة الحسابات', 'مراكز التكلفة', 'العملات وأسعار الصرف', 'السنوات المالية والفترات', 'الضرائب'];
export const allSections = ['المبيعات', 'المشتريات', 'النقد والشيكات', 'المحاسبة', 'التقارير', 'الإعدادات'];

export const PASSWORD = 'Amal2026Trade';
export const OWNER = 'سامي الخطيب';
export const COMPANY = 'شركة الأمل للتجارة';

export type Person = { name: string; role: string; key: string };
export const ACCOUNTANT: Person = { name: 'ليلى حداد', role: 'محاسب', key: 'accountant' };
export const DATA_ENTRY: Person = { name: 'يوسف ناصر', role: 'مدخل بيانات', key: 'entry' };

/** One address per test, person and project. */
export function emailOf(test_: string, key: string) {
  return `${test_}-${key}-${test.info().project.name}@example.test`;
}

/** S1-02, as in sign-in.spec.ts (F2's first step); ends on the shell, signed in as the owner. */
export async function register(page: Page, email: string) {
  await page.goto('/register');
  await field(page, 'اسم الشركة التجاري').fill(COMPANY);
  await field(page, 'اسم المالك').fill(OWNER);
  await field(page, 'البريد الإلكتروني').fill(email);
  await field(page, 'كلمة المرور').fill(PASSWORD);
  await field(page, 'تأكيد كلمة المرور').fill(PASSWORD);
  await page.getByRole('button', { name: 'إنشاء الشركة' }).click();
  // F2's second step: S1-12 (PK-03-P4-03).
  await expect(page).toHaveURL(/\/settings\/company$/);
}

/** S1-08's "مستخدم جديد", then S1-09 filled with a role and a first password; ends back on S1-08. */
export async function addUser(page: Page, person: Person, email: string) {
  await page.goto('/users');
  await expect(page.getByRole('heading', { level: 1, name: 'المستخدمون' })).toBeVisible();
  await page.getByRole('link', { name: 'مستخدم جديد' }).click();
  await expect(page.getByRole('heading', { level: 1, name: 'مستخدم جديد' })).toBeVisible();
  await expectArabicPage(page);
  await field(page, 'الاسم').fill(person.name);
  await field(page, 'البريد الإلكتروني').fill(email);
  await page.getByRole('combobox', { name: 'الدور' }).click();
  await page.getByRole('option', { name: person.role, exact: true }).click();
  await field(page, 'كلمة المرور').fill(PASSWORD);
  await field(page, 'تأكيد كلمة المرور').fill(PASSWORD);
  await expectNoHorizontalScroll(page);
  await page.getByRole('button', { name: 'حفظ', exact: true }).click();
  await expect(page.getByText('تمت إضافة المستخدم').first()).toBeVisible();
  await expect(page).toHaveURL(/\/users$/);
}

/** S1-01 in a new browser. The `browser` fixture of Playwright Test gives a new context the project's
 * `use` options (viewport, locale, base URL), so it is of the same project. */
export async function newBrowser(browser: Browser) {
  const context = await browser.newContext();
  return context.newPage();
}

export async function signIn(page: Page, email: string) {
  await page.goto('/login');
  await expect(page.getByRole('heading', { name: 'تسجيل الدخول' })).toBeVisible();
  await field(page, 'البريد الإلكتروني').fill(email);
  await field(page, 'كلمة المرور').fill(PASSWORD);
  await page.getByRole('button', { name: 'دخول', exact: true }).click();
}

/** The user menu's "تسجيل الخروج"; ends on S1-01. */
export async function signOut(page: Page, name: string) {
  await page.getByRole('button', { name: new RegExp(name) }).click();
  await page.getByRole('menuitem', { name: 'تسجيل الخروج' }).click();
  await expect(page).toHaveURL(/\/login/);
}

/** S1-07's two-factor tab, signed in: the current password, then the setup key, then a code
 * computed from it (support/totp.ts). Answers the key and the step its code spent. */
export async function turnOnTwoFactor(page: Page) {
  await page.goto('/account/two-factor');
  await expect(page.getByText('التحقق الثنائي غير مفعّل')).toBeVisible();
  await field(page, 'كلمة المرور الحالية').fill(PASSWORD);
  await page.getByRole('button', { name: 'تفعيل التحقق الثنائي' }).click();
  await expect(page.getByRole('img', { name: 'رمز QR لإعداد تطبيق المصادقة' })).toBeVisible();
  const key = (await page.locator('dd code').textContent()) ?? '';
  expect(key).toMatch(/^[A-Z2-7]{16,}$/);
  const confirmStep = stepAt();
  await field(page, 'رمز التحقق').fill(totp(key, confirmStep));
  await page.getByRole('button', { name: 'تأكيد', exact: true }).click();
  await expect(page.getByText('فُعّل التحقق الثنائي').first()).toBeVisible();
  await expect(page.getByRole('heading', { name: 'رموز الاسترداد' })).toBeVisible();
  await expectNoHorizontalScroll(page);
  return { key, confirmStep };
}

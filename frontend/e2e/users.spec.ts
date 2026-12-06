/// <reference lib="dom" />
import { expect, test, type Browser, type Page } from '@playwright/test';
import { resetBackend } from './support/backend';
import { stepAt, totp } from './support/totp';

// PK-02-P6-02: flow F1 with two-factor and the users step of F2 (plan B11) in a browser against the
// real backend (docs/tests.md section 8): the owner adds an accountant and a data-entry user on
// S1-08 and S1-09; each signs in in a browser of their own and sees only their sections (S1-06 part
// 1); the accountant turns two-factor on in S1-07 with a code computed here and signs in again
// through S1-05; the owner switches the data-entry user off and that browser returns to S1-01.
// Each test registers its own company.

test.beforeAll(() => resetBackend());

const PASSWORD = 'Amal2026Trade';
const OWNER = 'سامي الخطيب';

type Person = { name: string; role: string; key: string };
const ACCOUNTANT: Person = { name: 'ليلى حداد', role: 'محاسب', key: 'accountant' };
const DATA_ENTRY: Person = { name: 'يوسف ناصر', role: 'مدخل بيانات', key: 'entry' };

/** One address per test, person and project. */
function emailOf(test_: string, key: string) {
  return `${test_}-${key}-${test.info().project.name}@example.test`;
}

function field(page: Page, name: string) {
  return page.getByRole('textbox', { name, exact: true });
}

/** `GET /api/v1/me` with the browser's session; the Referer makes the request stateful for Sanctum. */
function me(page: Page) {
  return page.request.get('/api/v1/me', { headers: { Accept: 'application/json', Referer: page.url() } });
}

async function expectArabicPage(page: Page) {
  await expect(page.locator('html')).toHaveAttribute('lang', 'ar');
  await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
}

/** No horizontal scroll (390 wide on the phone project). */
async function expectNoHorizontalScroll(page: Page) {
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  expect(overflow).toBeLessThanOrEqual(0);
}

/** S1-02, as in sign-in.spec.ts; ends on the shell, signed in as the owner. */
async function register(page: Page, email: string) {
  await page.goto('/register');
  await field(page, 'اسم الشركة التجاري').fill('شركة الأمل للتجارة');
  await field(page, 'اسم المالك').fill(OWNER);
  await field(page, 'البريد الإلكتروني').fill(email);
  await field(page, 'كلمة المرور').fill(PASSWORD);
  await field(page, 'تأكيد كلمة المرور').fill(PASSWORD);
  await page.getByRole('button', { name: 'إنشاء الشركة' }).click();
  await expect(page).toHaveURL((url) => !url.pathname.startsWith('/register'));
}

/** S1-08's "مستخدم جديد", then S1-09 filled with a role and a first password; ends back on S1-08. */
async function addUser(page: Page, person: Person, email: string) {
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

/** S1-01 in a new browser of the same project (viewport, locale, base URL). */
async function newBrowser(browser: Browser) {
  const context = await browser.newContext();
  return context.newPage();
}

async function signIn(page: Page, email: string) {
  await page.goto('/login');
  await expect(page.getByRole('heading', { name: 'تسجيل الدخول' })).toBeVisible();
  await field(page, 'البريد الإلكتروني').fill(email);
  await field(page, 'كلمة المرور').fill(PASSWORD);
  await page.getByRole('button', { name: 'دخول', exact: true }).click();
}

/** The user menu's "تسجيل الخروج"; ends on S1-01. */
async function signOut(page: Page, name: string) {
  await page.getByRole('button', { name: new RegExp(name) }).click();
  await page.getByRole('menuitem', { name: 'تسجيل الخروج' }).click();
  await expect(page).toHaveURL(/\/login/);
}

/** The sidebar: on a phone it is the drawer, opened by the top bar's toggle. */
async function sidebar(page: Page) {
  const toggle = page.getByRole('button', { name: 'فتح القائمة' });
  if (await toggle.isVisible()) await toggle.click();
  return page.getByRole('navigation', { name: 'القائمة الرئيسية' });
}

// S1-06 part 1 (as in shell.spec.ts, there on a stubbed /me; here on the backend's own abilities).
const sales = ['فواتير المبيعات', 'مرتجعات المبيعات', 'العملاء'];
const purchases = ['فواتير المشتريات', 'مرتجعات المشتريات', 'الموردون'];
const cash = ['السندات', 'الشيكات', 'كشف حساب عميل أو مورد', 'أعمار الديون'];
const reports = ['كل التقارير', 'ميزان المراجعة', 'قائمة الدخل', 'الميزانية العمومية', 'كشف حساب', 'تقرير الضريبة'];
const accounting = ['القيود اليومية', 'دفتر الأستاذ', 'شجرة الحسابات', 'مراكز التكلفة', 'العملات وأسعار الصرف', 'السنوات المالية والفترات', 'الضرائب'];
const sectionsOf: Record<string, { home: string; sections: string[]; items: string[] }> = {
  accountant: {
    home: '/dashboard',
    sections: ['المبيعات', 'المشتريات', 'النقد والشيكات', 'المحاسبة', 'التقارير', 'الإعدادات'],
    items: ['لوحة التحكم', ...sales, ...purchases, ...cash, 'الصناديق والحسابات البنكية', ...accounting, ...reports, 'سجل التدقيق', 'استيراد البيانات'],
  },
  entry: {
    home: '/sales-invoices',
    sections: ['المبيعات', 'المشتريات', 'النقد والشيكات'],
    items: [...sales, ...purchases, ...cash],
  },
};

async function expectSections(page: Page, person: Person) {
  const expected = sectionsOf[person.key]!;
  await expect(page, person.key).toHaveURL(expected.home);
  await expectArabicPage(page);
  await expect(page.getByRole('button', { name: new RegExp(person.name) })).toBeVisible();
  const nav = await sidebar(page);
  await expect(nav.getByRole('heading', { level: 2 }), person.key).toHaveText(expected.sections);
  await expect(nav.getByRole('link'), person.key).toHaveText(expected.items);
  await expect(nav.getByRole('link', { name: 'المستخدمون' })).toHaveCount(0);
}

test('the owner adds users and each sees their sections', async ({ page, browser }) => {
  await register(page, emailOf('add', 'owner'));
  for (const person of [ACCOUNTANT, DATA_ENTRY]) await addUser(page, person, emailOf('add', person.key));

  // S1-08 lists both, active, with their roles.
  for (const person of [ACCOUNTANT, DATA_ENTRY]) {
    const row = page.getByRole('row', { name: new RegExp(person.name) }).or(page.getByRole('listitem').filter({ hasText: person.name }));
    await expect(row).toContainText(person.role);
    await expect(row).toContainText('نشط');
  }
  await expectNoHorizontalScroll(page);

  for (const person of [ACCOUNTANT, DATA_ENTRY]) {
    const theirs = await newBrowser(browser);
    await signIn(theirs, emailOf('add', person.key));
    await expectSections(theirs, person);
    const answer = await me(theirs);
    expect(answer.status()).toBe(200);
    const { data } = (await answer.json()) as { data: { user: { role: { key: string } }; abilities: string[] } };
    expect(data.user.role.key).toBe(person.key === 'entry' ? 'data_entry' : 'accountant');
    expect(data.abilities).not.toContain('users.manage');
    // The users page is not theirs. The API refuses the list to data entry and gives the accountant
    // (audit.view, for the user filter of S1-13) the id and name of each user only.
    const users = await theirs.request.get('/api/v1/users', { headers: { Accept: 'application/json', Referer: theirs.url() } });
    if (person.key === 'entry') expect(users.status()).toBe(403);
    else {
      expect(users.status()).toBe(200);
      const rows = ((await users.json()) as { data: object[] }).data;
      expect(rows.length).toBe(3);
      for (const row of rows) expect(Object.keys(row).sort()).toEqual(['id', 'name']);
    }
    await theirs.context().close();
  }
});

test('F1 with two-factor reaches home', async ({ page, browser }) => {
  await register(page, emailOf('2fa', 'owner'));
  const email = emailOf('2fa', ACCOUNTANT.key);
  await addUser(page, ACCOUNTANT, email);

  const accountant = await newBrowser(browser);
  await signIn(accountant, email);
  await expect(accountant).toHaveURL('/dashboard');

  // S1-07, the two-factor tab: the current password, then the setup key, then a code from it.
  await accountant.goto('/account/two-factor');
  await expect(accountant.getByText('التحقق الثنائي غير مفعّل')).toBeVisible();
  await field(accountant, 'كلمة المرور الحالية').fill(PASSWORD);
  await accountant.getByRole('button', { name: 'تفعيل التحقق الثنائي' }).click();
  await expect(accountant.getByRole('img', { name: 'رمز QR لإعداد تطبيق المصادقة' })).toBeVisible();
  const key = (await accountant.locator('dd code').textContent()) ?? '';
  expect(key).toMatch(/^[A-Z2-7]{16,}$/);
  const confirmStep = stepAt();
  await field(accountant, 'رمز التحقق').fill(totp(key, confirmStep));
  await accountant.getByRole('button', { name: 'تأكيد', exact: true }).click();
  await expect(accountant.getByText('فُعّل التحقق الثنائي').first()).toBeVisible();
  await expect(accountant.getByRole('heading', { name: 'رموز الاسترداد' })).toBeVisible();
  await expectNoHorizontalScroll(accountant);

  // F1: the password, then S1-05. The step used at the confirm is spent (TwoFactorService marks it),
  // so the code is of a later step: the one now, or the next while still in the same step.
  await signOut(accountant, ACCOUNTANT.name);
  await signIn(accountant, email);
  await expect(accountant).toHaveURL('/two-factor');
  await expect(accountant.getByRole('heading', { name: 'رمز التحقق' })).toBeVisible();
  await expectArabicPage(accountant);
  await expectNoHorizontalScroll(accountant);
  expect((await me(accountant)).status()).toBe(401);
  await field(accountant, 'رمز التحقق').fill(totp(key, Math.max(stepAt(), confirmStep + 1)));
  await accountant.getByRole('button', { name: 'تحقق', exact: true }).click();

  await expectSections(accountant, ACCOUNTANT);
  const answer = await me(accountant);
  expect(answer.status()).toBe(200);
  const { data } = (await answer.json()) as { data: { user: { email: string; two_factor_enabled: boolean } } };
  expect(data.user).toMatchObject({ email, two_factor_enabled: true });
  await accountant.context().close();
});

test('a switched-off user is signed out', async ({ page, browser }) => {
  await register(page, emailOf('off', 'owner'));
  const email = emailOf('off', DATA_ENTRY.key);
  await addUser(page, DATA_ENTRY, email);

  const entry = await newBrowser(browser);
  await signIn(entry, email);
  await expectSections(entry, DATA_ENTRY);

  // S1-08's row menu: "تعطيل", then the confirm dialog.
  await page.getByRole('button', { name: new RegExp(`إجراءات.*${DATA_ENTRY.name}`) }).click();
  await page.getByRole('menuitem', { name: 'تعطيل' }).click();
  const dialog = page.getByRole('alertdialog').or(page.getByRole('dialog'));
  await expect(dialog).toContainText('سيُخرج المستخدم من كل جلساته');
  await dialog.getByRole('button', { name: 'تعطيل', exact: true }).click();
  await expect(page.getByText('عُطِّل').first()).toBeVisible();
  const row = page.getByRole('row', { name: new RegExp(DATA_ENTRY.name) }).or(page.getByRole('listitem').filter({ hasText: DATA_ENTRY.name }));
  await expect(row).toContainText('معطَّل');

  // That browser's next call is a 401, and the app sends it to S1-01.
  await entry.reload();
  await expect(entry).toHaveURL(/\/login/);
  await expect(entry.getByRole('heading', { name: 'تسجيل الدخول' })).toBeVisible();
  expect((await me(entry)).status()).toBe(401);

  // And the password alone no longer signs in: the backend answers as for a wrong password.
  const refused = entry.waitForResponse((response) => response.url().endsWith('/api/v1/login'));
  await signIn(entry, email);
  expect((await refused).status()).toBe(422);
  await expect(entry.getByText('البريد أو كلمة المرور غير صحيحة')).toBeVisible();
  await expect(entry).toHaveURL(/\/login/);
  expect((await me(entry)).status()).toBe(401);
  await entry.context().close();
});

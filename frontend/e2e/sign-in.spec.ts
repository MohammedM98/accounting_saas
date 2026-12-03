/// <reference lib="dom" />
import { expect, test, type Page } from '@playwright/test';
import { resetBackend } from './support/backend';

// PK-01-P6-02: flow F1 without two-factor and the first step of F2 (plan B11) in a browser against
// the real backend (docs/tests.md section 8): S1-02 registers a company, the shell signs out, S1-01
// signs in, and a wrong password shows its message. Each test registers its own company.

test.beforeAll(() => resetBackend());

const PASSWORD = 'Amal2026Trade';

/** The address of the owner of this test's company: one per test and project. */
function emailOf(key: string) {
  return `${key}-${test.info().project.name}@example.test`;
}

async function expectArabicPage(page: Page) {
  await expect(page.locator('html')).toHaveAttribute('lang', 'ar');
  await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
}

/** A field by its accessible name. */
function field(page: Page, name: string) {
  return page.getByRole('textbox', { name, exact: true });
}

/** The password field, by its label alone (on S1-01 the show button beside it is not part of its name). */
function passwordField(page: Page) {
  return field(page, 'كلمة المرور');
}

/** `GET /api/v1/me` with the browser's session; the Referer makes the request stateful for Sanctum. */
function me(page: Page) {
  return page.request.get('/api/v1/me', { headers: { Accept: 'application/json', Referer: page.url() } });
}

/** No horizontal scroll (390 wide on the phone project). */
async function expectNoHorizontalScroll(page: Page) {
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  expect(overflow).toBeLessThanOrEqual(0);
}

/** S1-02 filled with the company of gate G5, base currency ILS; ends on the shell, signed in. */
async function register(page: Page, email: string) {
  await page.goto('/register');
  await expectArabicPage(page);
  await expect(page.getByRole('heading', { name: 'تسجيل شركة جديدة' })).toBeVisible();
  await expectNoHorizontalScroll(page);
  await field(page, 'اسم الشركة التجاري').fill('شركة الأمل للتجارة');
  await field(page, 'اسم المالك').fill('سامي الخطيب');
  await field(page, 'البريد الإلكتروني').fill(email);
  await passwordField(page).fill(PASSWORD);
  await field(page, 'تأكيد كلمة المرور').fill(PASSWORD);
  await page.getByRole('button', { name: 'إنشاء الشركة' }).click();
  await expect(page).toHaveURL((url) => !url.pathname.startsWith('/register'));
}

/** The user menu's "تسجيل الخروج"; ends on S1-01. */
async function signOut(page: Page) {
  await page.getByRole('button', { name: /سامي الخطيب/ }).click();
  await page.getByRole('menuitem', { name: 'تسجيل الخروج' }).click();
  await expect(page).toHaveURL(/\/login/);
  await expect(page.getByRole('heading', { name: 'تسجيل الدخول' })).toBeVisible();
}

async function signIn(page: Page, email: string, password: string) {
  await field(page, 'البريد الإلكتروني').fill(email);
  await passwordField(page).fill(password);
  await page.getByRole('button', { name: 'دخول', exact: true }).click();
}

test('F2 registers a company and lands signed in', async ({ page }) => {
  const email = emailOf('f2');
  await register(page, email);

  await expect(page.getByText('تم إنشاء الشركة')).toBeVisible();
  await expect(page.getByText('لم يُؤكَّد بريدك الإلكتروني بعد')).toBeVisible();
  await expect(page.getByText('شركة الأمل للتجارة').first()).toBeVisible();
  await expectNoHorizontalScroll(page);

  // The session is the backend's: /me answers the new owner and company, base currency ILS.
  const answer = await me(page);
  expect(answer.status()).toBe(200);
  const { data } = (await answer.json()) as { data: { user: { email: string; is_owner: boolean }; company: { name: string; base_currency_code: string } } };
  expect(data.user).toMatchObject({ email, is_owner: true });
  expect(data.company).toMatchObject({ name: 'شركة الأمل للتجارة', base_currency_code: 'ILS' });
});

test('F1 signs out and in', async ({ page }) => {
  const email = emailOf('f1');
  await register(page, email);
  await signOut(page);
  await expectArabicPage(page);
  await expectNoHorizontalScroll(page);
  const after = await me(page);
  expect(after.status()).toBe(401);

  await signIn(page, email, PASSWORD);
  await expect(page).toHaveURL((url) => !url.pathname.startsWith('/login'));
  await expect(page.getByRole('button', { name: /سامي الخطيب/ })).toBeVisible();
  const answer = await me(page);
  expect(answer.status()).toBe(200);
});

test('a wrong password shows invalid_credentials', async ({ page }) => {
  const email = emailOf('wrong');
  await register(page, email);
  await signOut(page);

  await signIn(page, email, 'Wrong2026Password');
  // Beside the email (S1-01 parts 3 and 7): the email stays, the password is cleared and focused.
  const emailField = field(page, 'البريد الإلكتروني');
  await expect(page.getByText('البريد أو كلمة المرور غير صحيحة')).toBeVisible();
  await expect(emailField).toHaveAttribute('aria-invalid', 'true');
  await expect(emailField).toHaveValue(email);
  const password = passwordField(page);
  await expect(password).toHaveValue('');
  await expect(password).toBeFocused();
  await expect(page).toHaveURL(/\/login/);
  await expectNoHorizontalScroll(page);
});

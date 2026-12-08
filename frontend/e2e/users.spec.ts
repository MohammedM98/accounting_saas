import { expect, test, type Page } from '@playwright/test';
import { resetBackend } from './support/backend';
import { ACCOUNTANT, accounting, addUser, allSections, cash, DATA_ENTRY, emailOf, expectArabicPage, expectNoHorizontalScroll, field, me, newBrowser, type Person, purchases, register, reports, sales, sidebar, signIn, signOut, turnOnTwoFactor } from './support/page';
import { stepAt, totp } from './support/totp';

// PK-02-P6-02: flow F1 with two-factor and the users step of F2 (plan B11) in a browser against the
// real backend (docs/tests.md section 8): the owner adds an accountant and a data-entry user on
// S1-08 and S1-09; each signs in in a browser of their own and sees only their sections (S1-06 part
// 1); the accountant turns two-factor on in S1-07 with a code computed here and signs in again
// through S1-05; the owner switches the data-entry user off and that browser returns to S1-01.
// Each test registers its own company.

test.beforeAll(() => resetBackend());

// S1-06 part 1 on the backend's own abilities (shell.spec.ts checks it on a stubbed /me).
const sectionsOf: Record<string, { home: string; sections: string[]; items: string[] }> = {
  accountant: {
    home: '/dashboard',
    sections: allSections,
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

  // S1-07, the two-factor tab.
  const { key, confirmStep } = await turnOnTwoFactor(accountant);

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

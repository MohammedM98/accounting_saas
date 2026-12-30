import { crc32, deflateSync } from 'node:zlib';
import { expect, test, type Locator, type Page } from '@playwright/test';
import { resetBackend } from './support/backend';
import { INVOICES_HOME, addUser, COMPANY, DATA_ENTRY, emailOf, expectArabicPage, expectNoHorizontalScroll, field, get, me, newBrowser, OWNER, register, sidebar, signIn, turnOnTwoFactor } from './support/page';

// PK-03-P6-02: F2 to the settings and the audit log (plan B11) in a browser against the real backend
// (docs/tests.md section 8): the company registers and lands on S1-12; the owner saves the company
// data and a logo; adds the branch «رام الله» on S1-11 and makes it the default; turns
// require_two_factor on (after their own two-factor, decision 70) and a user without two-factor is
// held on the two-factor tab of S1-07; S1-13 shows the registration, the settings change and the
// branch change. Each test registers its own company.

test.beforeAll(() => resetBackend());

const LEGAL_NAME = 'شركة الأمل للتجارة م.خ.';
const TAX_NUMBER = '562345678';
const ADDRESS = 'رام الله، شارع الإرسال';
const BRANCH = { code: 'RAM', name: 'رام الله' };

/** A real PNG of the given size, in the company's teal (the server reads its type and size from the content). */
function png(width: number, height: number): Buffer {
  const chunk = (type: string, data: Buffer) => {
    const body = Buffer.concat([Buffer.from(type, 'ascii'), data]);
    const length = Buffer.alloc(4);
    length.writeUInt32BE(data.length);
    const crc = Buffer.alloc(4);
    crc.writeUInt32BE(crc32(body));
    return Buffer.concat([length, body, crc]);
  };
  const header = Buffer.alloc(13);
  header.writeUInt32BE(width, 0);
  header.writeUInt32BE(height, 4);
  header[8] = 8; // bits per channel
  header[9] = 2; // RGB
  const row = Buffer.concat([Buffer.from([0]), Buffer.from(Array.from({ length: width }, () => [0x1a, 0x75, 0x69]).flat())]);
  const pixels = deflateSync(Buffer.concat(Array.from({ length: height }, () => row)));
  return Buffer.concat([Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]), chunk('IHDR', header), chunk('IDAT', pixels), chunk('IEND', Buffer.alloc(0))]);
}

/** An answer of the API to this browser, waited for while `act` runs. */
async function answer(page: Page, method: string, path: string, act: () => Promise<unknown>) {
  const response = page.waitForResponse((r) => r.request().method() === method && new URL(r.url()).pathname === path);
  await act();
  return response;
}

/** The company data tab of S1-12: identity and contact, saved with «حفظ». */
async function saveCompanyData(page: Page) {
  await page.goto('/settings/company');
  await field(page, 'الاسم القانوني').fill(LEGAL_NAME);
  await field(page, 'الرقم الضريبي').fill(TAX_NUMBER);
  await field(page, 'العنوان').fill(ADDRESS);
  const saved = await answer(page, 'PUT', '/api/v1/settings', () => page.getByRole('button', { name: 'حفظ', exact: true }).click());
  expect(saved.status()).toBe(200);
  await expect(page.getByText('تم الحفظ').first()).toBeVisible();
}

/** S1-11: «فرع جديد» in its dialog, then «جعله الافتراضي» from the row menu. */
async function addDefaultBranch(page: Page) {
  await page.goto('/branches');
  await expect(page.getByRole('heading', { level: 1, name: 'الفروع' })).toBeVisible();
  await page.getByRole('button', { name: 'فرع جديد' }).click();
  const dialog = page.getByRole('dialog', { name: 'فرع جديد' });
  await field(page, 'الرمز').fill(BRANCH.code);
  await field(page, 'الاسم').fill(BRANCH.name);
  const added = await answer(page, 'POST', '/api/v1/branches', () => dialog.getByRole('button', { name: 'حفظ', exact: true }).click());
  expect(added.status()).toBe(201);
  await expect(page.getByText('تمت إضافة الفرع').first()).toBeVisible();
  await expect(dialog).toBeHidden();

  // The row menu is named by the branch's code.
  const { data } = (await added.json()) as { data: { id: number } };
  await page.getByRole('button', { name: `إجراءات ${BRANCH.code}` }).click();
  const made = await answer(page, 'POST', `/api/v1/branches/${data.id}/make-default`, () => page.getByRole('menuitem', { name: 'جعله الافتراضي' }).click());
  expect(made.status()).toBe(200);
  await expect(page.getByText(new RegExp(`أصبح.*${BRANCH.name}.*الفرع الافتراضي`)).first()).toBeVisible();
  return data.id;
}

/** A row of a list by a text in it: the table's row on a desktop, the card on a phone. */
function rowOf(page: Page, text: string) {
  return page.getByRole('row').filter({ hasText: text }).or(page.getByRole('listitem').filter({ hasText: text }));
}

const isPhone = () => test.info().project.name === 'phone';

/** S1-13's record-type filter: inline on a desktop, in the «تصفية» sheet on a phone. Waits for the list's answer. */
async function filterByType(page: Page, type: string, table: string) {
  let scope: Page | Locator = page;
  if (isPhone()) {
    await page.getByRole('button', { name: /^تصفية/ }).click();
    scope = page.getByRole('dialog', { name: 'تصفية' });
  }
  await scope.getByRole('combobox', { name: 'نوع السجل' }).click();
  const list = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/v1/audit-logs' && new URL(r.url()).searchParams.get('filter[auditable_type]') === table);
  await page.getByRole('option', { name: type, exact: true }).click();
  expect((await list).status()).toBe(200);
  if (isPhone()) await scope.getByRole('button', { name: 'تم', exact: true }).click();
}

/**
 * Every row of the log's page as text, each with its opened view (before and after, the record, the
 * browser): the row opened in place on a desktop, the sheet on a phone (whose card shows only when,
 * who and what).
 */
async function auditRows(page: Page, count: number): Promise<string[]> {
  const texts: string[] = [];
  if (isPhone()) {
    const cards = page.getByRole('list', { name: 'سجل التدقيق' }).getByRole('listitem');
    await expect(cards).toHaveCount(count);
    for (let i = 0; i < count; i++) {
      // The card first: the sheet is modal, so the list behind it leaves the accessibility tree.
      const card = await cards.nth(i).innerText();
      await cards.nth(i).getByRole('button').click();
      const sheet = page.getByRole('dialog');
      await expect(sheet).toBeVisible();
      texts.push(`${card}\n${await sheet.innerText()}`);
      await page.keyboard.press('Escape');
      await expect(sheet).toBeHidden();
    }
  } else {
    const rows = page.getByRole('table', { name: 'سجل التدقيق' }).locator('tr[aria-expanded]');
    await expect(rows).toHaveCount(count);
    for (let i = 0; i < count; i++) {
      const row = rows.nth(i);
      await row.click();
      await expect(row).toHaveAttribute('aria-expanded', 'true');
      const view = page.locator(`[id="${await row.getAttribute('aria-controls')}"]`);
      texts.push(`${await row.innerText()}\n${await view.innerText()}`);
    }
  }
  return texts;
}

/** The one row whose text holds every part. */
function expectOneRow(rows: string[], ...parts: (string | RegExp)[]) {
  const holds = (row: string, part: string | RegExp) => (typeof part === 'string' ? row.includes(part) : part.test(row));
  expect(rows.filter((row) => parts.every((part) => holds(row, part))), `${parts.join(' · ')}\n---\n${rows.join('\n---\n')}`).toHaveLength(1);
}

test('F2 registers and lands on the settings', async ({ page }) => {
  await register(page, emailOf('f2', 'owner'));
  await expect(page.getByRole('heading', { level: 1, name: 'إعدادات الشركة' })).toBeVisible();
  await expect(page.getByRole('tab', { name: 'بيانات الشركة' })).toHaveAttribute('aria-selected', 'true');
  await expect(field(page, 'اسم الشركة التجاري')).toHaveValue(COMPANY);
  await expect(page.getByRole('link', { name: 'الخطوة التالية: شجرة الحسابات' })).toBeVisible();
  await expectArabicPage(page);
  await expectNoHorizontalScroll(page);

  await saveCompanyData(page);

  // The logo: one wider than 4096 pixels is refused (decision 78), a small PNG is stored and shown.
  const upload = page.locator('input[type=file]');
  const refused = await answer(page, 'POST', '/api/v1/settings/logo', () => upload.setInputFiles({ name: 'wide.png', mimeType: 'image/png', buffer: png(5000, 4) }));
  expect(refused.status()).toBe(422);
  expect(((await refused.json()) as { code: string }).code).toBe('file_invalid');
  await expect(page.getByText('الشعار صورة PNG أو JPEG بحجم 5 ميغابايت وأبعاد 4096 × 4096 بكسل على الأكثر')).toBeVisible();
  await expect(page.getByText('لا يوجد شعار')).toBeVisible();

  const stored = await answer(page, 'POST', '/api/v1/settings/logo', () => upload.setInputFiles({ name: 'logo.png', mimeType: 'image/png', buffer: png(64, 64) }));
  expect(stored.status()).toBe(200);
  await expect(page.getByText('تم رفع الشعار').first()).toBeVisible();
  const logo = page.getByRole('img', { name: `شعار ${COMPANY}` });
  await expect(logo).toBeVisible();
  await expect.poll(() => logo.evaluate((image: HTMLImageElement) => image.naturalWidth)).toBe(64);

  // A reload reads what the server holds; every printed document carries it (`/me`'s company_header).
  await page.reload();
  await expect(field(page, 'الاسم القانوني')).toHaveValue(LEGAL_NAME);
  await expect(field(page, 'الرقم الضريبي')).toHaveValue(TAX_NUMBER);
  await expect(field(page, 'العنوان')).toHaveValue(ADDRESS);
  await expect(page.getByRole('img', { name: `شعار ${COMPANY}` })).toBeVisible();
  const { data } = (await (await me(page)).json()) as { data: { company_header: Record<string, unknown> } };
  expect(data.company_header).toMatchObject({ name: COMPANY, legal_name: LEGAL_NAME, tax_number: TAX_NUMBER, address: ADDRESS, has_logo: true });
});

test('a new default branch moves the badge', async ({ page }) => {
  await register(page, emailOf('branch', 'owner'));
  const id = await addDefaultBranch(page);

  // S1-11 part 8: when the list reloads, only the new branch has the badge, and the setting is it.
  await page.reload();
  const added = rowOf(page, BRANCH.name);
  const main = rowOf(page, 'الفرع الرئيسي');
  await expect(added).toContainText('الافتراضي');
  await expect(added.getByText('نشط', { exact: true })).toBeVisible();
  await expect(main).toBeVisible();
  await expect(main).not.toContainText('الافتراضي');
  await expectNoHorizontalScroll(page);
  const settings = (await (await get(page, '/api/v1/settings')).json()) as { data: { settings: { default_branch_id: number } } };
  expect(settings.data.settings.default_branch_id).toBe(id);

  // S1-12's defaults tab names it, with its link to S1-11.
  await page.goto('/settings/defaults');
  await expect(page.getByRole('link', { name: BRANCH.name })).toHaveAttribute('href', '/branches');
});

test('require two-factor sends a user to the two-factor tab', async ({ page, browser }) => {
  await register(page, emailOf('2fa', 'owner'));
  const email = emailOf('2fa', DATA_ENTRY.key);
  await addUser(page, DATA_ENTRY, email);

  // Decision 70: the switch is refused while the owner has no two-factor of their own.
  await page.goto('/settings/defaults');
  const require = page.getByRole('switch', { name: 'إلزام التحقق الثنائي لكل المستخدمين' });
  await require.click();
  const refused = await answer(page, 'PUT', '/api/v1/settings', () => page.getByRole('button', { name: 'حفظ', exact: true }).click());
  expect(refused.status()).toBe(422);
  await expect(page.getByText('فعّل التحقق الثنائي لحسابك أولاً').first()).toBeVisible();

  // The owner's own two-factor first, then the switch.
  await turnOnTwoFactor(page);
  await page.goto('/settings/defaults');
  await expect(require).not.toBeChecked();
  await require.click();
  await expect(require).toBeChecked();
  const saved = await answer(page, 'PUT', '/api/v1/settings', () => page.getByRole('button', { name: 'حفظ', exact: true }).click());
  expect(saved.status()).toBe(200);
  await expect(page.getByText('تم الحفظ').first()).toBeVisible();
  const owner = (await (await me(page)).json()) as { data: { require_two_factor: boolean } };
  expect(owner.data.require_two_factor).toBe(true);

  // The data-entry user signs in and is held on the two-factor tab, whatever page they open; the
  // shell shows no menu, and the API refuses their company calls (SB-07).
  const entry = await newBrowser(browser);
  // Closed even when a check fails: the worker runs the rest of the suite.
  try {
    await signIn(entry, email);
    await expect(entry).toHaveURL('/account/two-factor');
    await expect(entry.getByText('التحقق الثنائي غير مفعّل')).toBeVisible();
    await expect(entry.getByRole('navigation', { name: 'القائمة الرئيسية' })).toHaveCount(0);
    await expect(entry.getByRole('button', { name: 'فتح القائمة' })).toHaveCount(0);
    await expectArabicPage(entry);
    await expectNoHorizontalScroll(entry);
    await entry.goto('/sales-invoices');
    await expect(entry).toHaveURL('/account/two-factor');
    const blocked = await get(entry, '/api/v1/branches');
    expect(blocked.status()).toBe(403);
    expect(((await blocked.json()) as { code: string }).code).toBe('two_factor_required');

    // Once they turn it on and have seen the recovery codes, «متابعة» opens their home and sections.
    await turnOnTwoFactor(entry);
    await entry.getByRole('button', { name: 'متابعة', exact: true }).click();
    await expect(entry).toHaveURL(INVOICES_HOME);
    const nav = await sidebar(entry);
    await expect(nav.getByRole('link', { name: 'فواتير المبيعات' })).toBeVisible();
    expect((await get(entry, '/api/v1/branches')).status()).toBe(200);
  } finally {
    await entry.context().close();
  }
});

test('the audit log shows the changes', async ({ page }) => {
  await register(page, emailOf('audit', 'owner'));
  await saveCompanyData(page);
  await addDefaultBranch(page);

  await page.goto('/audit-log');
  await expect(page.getByRole('heading', { level: 1, name: 'سجل التدقيق' })).toBeVisible();
  await expectArabicPage(page);

  // The company: created at registration, then the settings change by the owner, before and after.
  await filterByType(page, 'شركة', 'tenants');
  const company = await auditRows(page, 2);
  expectOneRow(company, 'إنشاء', COMPANY);
  expectOneRow(company, 'تعديل', OWNER, 'الاسم القانوني', LEGAL_NAME, 'الرقم الضريبي', TAX_NUMBER);

  // The branches: the main one created at registration, «رام الله» created, then the default moved
  // from one to the other.
  await filterByType(page, 'فرع', 'branches');
  const branches = await auditRows(page, 4);
  expectOneRow(branches, 'إنشاء', 'الفرع الرئيسي');
  expectOneRow(branches, 'إنشاء', OWNER, BRANCH.name, BRANCH.code);
  // The field with its before and after: «الافتراضي» shows in every branch row's view, created ones too.
  expectOneRow(branches, 'تعديل', OWNER, BRANCH.name, /الافتراضي\s+لا\s+نعم/);
  expectOneRow(branches, 'تعديل', OWNER, 'الفرع الرئيسي', /الافتراضي\s+نعم\s+لا/);
  await expectNoHorizontalScroll(page);
});

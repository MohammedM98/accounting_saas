import { expect, test, type Locator, type Page } from '@playwright/test';
import { resetBackend } from './support/backend';
import { emailOf, expectArabicPage, expectNoHorizontalScroll, field, get, newBrowser, register } from './support/page';

// PK-04-P6-02: F2 from the settings to the users (plan B11) in a browser against the real backend
// (docs/tests.md section 8): the company registers and lands on S1-12; its link opens the seeded chart
// of S2-01; "الأصول" opens; a search for "صندوق" shows its matches with their paths; the bank
// "بنك فلسطين" is added under the seeded group "البنوك" through S2-02; S2-03 takes a USD rate, which
// shows as the latest; S2-04 creates 2026 with its 12 periods and locks January; February can be
// neither locked ahead of January nor unlocked out of order (V-06, on the screen and on the server);
// and its link opens the users of S1-08. The five tests are one flow on one company,
// in order (serial), so a project registers once.

test.describe.configure({ mode: 'serial' });

const BANK = { code: '1111', name: 'بنك فلسطين' };
const USD_RATE = '3.65';
// The periods' names (the months as they are named in Palestine).
const MONTHS = ['كانون الثاني', 'شباط', 'آذار', 'نيسان', 'أيار', 'حزيران', 'تموز', 'آب', 'أيلول', 'تشرين الأول', 'تشرين الثاني', 'كانون الأول'];

let page: Page;

test.beforeAll(async ({ browser }) => {
  resetBackend();
  page = await newBrowser(browser);
});

test.afterAll(async () => {
  await page.context().close();
});

const isPhone = () => test.info().project.name === 'phone';

/** A row of a list by a text in it: the table's row on a desktop, the card on a phone. */
function rowOf(scope: Page | Locator, text: string | RegExp) {
  return scope
    .getByRole('row')
    .filter({ hasText: text })
    .or(scope.getByRole('listitem').filter({ hasText: text }));
}

/** The body rows of a named table, or the items of the named list that stands for it on a phone. */
function listOf(scope: Page | Locator, name: string) {
  // Both are drawn, one hidden by the width (display: none), which getByRole leaves out.
  return scope.getByRole('table', { name }).locator('tbody').getByRole('row').or(scope.getByRole('list', { name }).getByRole('listitem'));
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

test('F2 opens the seeded chart', async () => {
  await register(page, emailOf('chart', 'owner'));

  // S1-12's link to the next step of F2; the tree loads the top level only (S2-01 part 8).
  const top = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/v1/accounts' && new URL(r.url()).searchParams.get('filter[parent_id]') === 'null');
  await page.getByRole('link', { name: 'الخطوة التالية: شجرة الحسابات' }).click();
  await expect(page).toHaveURL(/\/accounts/);
  expect((await top).status()).toBe(200);
  await expect(page.getByRole('heading', { level: 1, name: 'شجرة الحسابات' })).toBeVisible();
  await expectArabicPage(page);
  for (const name of ['الأصول', 'الخصوم', 'حقوق الملكية', 'الإيرادات', 'المصروفات']) await expect(rowOf(page, name)).toBeVisible();
  await expect(page.getByText('5 حسابات رئيسية')).toBeVisible();

  // Opening "الأصول" loads its children with one call.
  const children = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/v1/accounts' && /^\d+$/.test(new URL(r.url()).searchParams.get('filter[parent_id]') ?? ''));
  await page.getByRole('button', { name: 'فتح الأصول', exact: true }).click();
  expect((await children).status()).toBe(200);
  await expect(page.getByRole('button', { name: 'إغلاق الأصول', exact: true })).toHaveAttribute('aria-expanded', 'true');
  await expect(rowOf(page, 'الأصول المتداولة')).toBeVisible();
  await expect(rowOf(page, 'الأصول الثابتة')).toBeVisible();
  await expectNoHorizontalScroll(page);

  // A search for "صندوق" is a flat list of matches, each with its path.
  const search = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/v1/accounts' && new URL(r.url()).searchParams.get('search') === 'صندوق');
  await page.getByRole('searchbox', { name: 'ابحث بالرمز أو الاسم' }).fill('صندوق');
  expect((await search).status()).toBe(200);
  const cash = rowOf(page, 'الصندوق الرئيسي');
  await expect(cash).toContainText('1101');
  await expect(cash).toContainText('الأصول › الأصول المتداولة');
  await expect(rowOf(page, 'شيكات في الصندوق')).toContainText('الأصول › الأصول المتداولة');
  await expect(rowOf(page, 'الخصوم')).toHaveCount(0);
  await expectNoHorizontalScroll(page);
});

test('adds a bank under the seeded banks group', async () => {
  await page.goto('/accounts?search=' + encodeURIComponent('البنوك'));
  const banks = rowOf(page, 'البنوك');
  await expect(banks).toContainText('1110');
  await banks.getByRole('button', { name: /إجراءات/ }).click();
  await page.getByRole('menuitem', { name: 'إضافة حساب فرعي' }).click();

  // S2-02 opens with the group as the parent and its type, locked.
  await expect(page).toHaveURL(/\/accounts\/new\?parent_id=\d+/);
  await expect(page.getByRole('heading', { level: 1, name: 'حساب جديد' })).toBeVisible();
  await expect(page.getByRole('combobox', { name: 'الحساب الأب' })).toHaveValue(/البنوك/);
  await expect(page.getByRole('combobox', { name: 'النوع' })).toBeDisabled();
  await field(page, 'رمز الحساب').fill(BANK.code);
  await field(page, 'اسم الحساب').fill(BANK.name);
  await expectNoHorizontalScroll(page);
  const saved = await answer('POST', '/api/v1/accounts', () => page.getByRole('button', { name: 'حفظ', exact: true }).click());
  expect(saved.status()).toBe(201);
  const { data } = (await saved.json()) as {
    data: { level: number; type: string; is_group: boolean; parent_id: number };
  };
  expect(data).toMatchObject({ level: 4, type: 'asset', is_group: false });

  // Back on S2-01 with the group open and the bank marked under it.
  // Names in a message are wrapped in Unicode isolates (U+2068 … U+2069).
  await expect(page.getByText(`أُضيف الحساب \u2068${BANK.name}\u2069`).first()).toBeVisible();
  await expect(page).toHaveURL(/\/accounts(\?|$)/);
  // The table and the phone's list are both drawn, one hidden by the width.
  const bank = page.locator('[data-marked]:visible');
  await expect(bank).toHaveCount(1);
  await expect(bank).toContainText(BANK.code);
  await expect(bank).toContainText(BANK.name);
  await expect(bank).toBeFocused();
  // Under its group: the row right after "البنوك" in the tree (the table, or the phone's list).
  const rows = await listOf(page, 'شجرة الحسابات').allInnerTexts();
  const group = rows.findIndex((text) => text.includes('1110') && text.includes('البنوك'));
  expect(group, rows.join('\n')).toBeGreaterThan(-1);
  expect(rows[group + 1]).toContain(BANK.name);
  await expectNoHorizontalScroll(page);

  // The server agrees: the bank is the only child of "البنوك".
  const list = await get(page, `/api/v1/accounts?filter[parent_id]=${data.parent_id}`);
  const children = ((await list.json()) as { data: { code: string; name_ar: string }[] }).data;
  expect(children.map((row) => [row.code, row.name_ar])).toEqual([[BANK.code, BANK.name]]);
});

test('a USD rate shows as the latest', async () => {
  await page.goto('/currencies');
  await expect(page.getByRole('heading', { level: 1, name: 'العملات وأسعار الصرف' })).toBeVisible();
  await expectArabicPage(page);
  const usd = rowOf(page, 'USD');
  await usd.click();
  await expect(page).toHaveURL(/\/currencies\/\d+\/rates$/);
  await expect(page.getByText('لا أسعار لهذه العملة بعد')).toBeVisible();

  // "سعر جديد" above the rates, and again in the empty state.
  await page.getByRole('button', { name: 'سعر جديد' }).first().click();
  const dialog = page.getByRole('dialog', { name: 'سعر جديد' });
  await dialog.getByRole('textbox', { name: 'السعر' }).fill(USD_RATE);
  const saved = await answer('POST', '/api/v1/exchange-rates', () => dialog.getByRole('button', { name: 'حفظ', exact: true }).click());
  expect(saved.status()).toBe(201);
  const { data } = (await saved.json()) as {
    data: { currency_id: number; rate: string; rate_date: string };
  };
  expect(data.rate).toBe('3.65000000');
  await expect(page.getByText('تمت إضافة السعر').first()).toBeVisible();
  await expect(dialog).toBeHidden();
  // The rates pane holds the one rate, on its day (dd/mm/yyyy).
  const day = data.rate_date.split('-').reverse().join('/');
  const rates = listOf(page, 'أسعار الصرف');
  await expect(rates).toHaveCount(1);
  await expect(rates).toContainText(day);
  await expect(rates).toContainText('3.65000000');

  // The currencies list shows it as USD's latest, and so does the latest-rate endpoint of the documents.
  if (isPhone()) await page.getByRole('link', { name: 'العودة إلى العملات' }).click();
  const usdRow = listOf(page, 'العملات').filter({ hasText: 'USD' });
  await expect(usdRow).toContainText('3.65000000');
  // The phone's card shows the rate without its date.
  if (!isPhone()) await expect(usdRow).toContainText(day);
  const latest = await get(page, `/api/v1/exchange-rates/latest?currency_id=${data.currency_id}&date=${data.rate_date}`);
  expect(latest.status()).toBe(200);
  expect(((await latest.json()) as { data: unknown }).data).toMatchObject({
    currency_id: data.currency_id,
    rate: '3.65000000',
    rate_date: data.rate_date,
  });
});

test('the first year makes 12 periods', async () => {
  await page.goto('/accounts');
  await page.getByRole('link', { name: 'الخطوة التالية: السنة المالية' }).click();
  await expect(page).toHaveURL(/\/fiscal-years$/);
  await expect(page.getByRole('heading', { level: 1, name: 'السنوات المالية والفترات' })).toBeVisible();
  await expect(page.getByText('لا توجد سنة مالية بعد. أنشئ أول سنة لتبدأ الترحيل')).toBeVisible();

  await page.getByRole('button', { name: 'سنة مالية جديدة' }).first().click();
  const dialog = page.getByRole('dialog', { name: 'سنة مالية جديدة' });
  await dialog.getByRole('textbox', { name: 'اسم السنة', exact: true }).fill('2026');
  await dialog.getByRole('textbox', { name: 'تاريخ البداية' }).fill('01/01/2026');
  await dialog.getByRole('textbox', { name: 'تاريخ النهاية' }).fill('31/12/2026');
  const saved = await answer('POST', '/api/v1/fiscal-years', () => dialog.getByRole('button', { name: 'حفظ', exact: true }).click());
  expect(saved.status()).toBe(201);
  const { data } = (await saved.json()) as {
    data: {
      periods: {
        number: number;
        start_date: string;
        end_date: string;
        status: string;
      }[];
    };
  };
  expect(data.periods).toHaveLength(12);
  await expect(page.getByText('أُنشئت السنة 2026 بفتراتها').first()).toBeVisible();

  // January to December, in order, each open, with its own first and last day.
  const periods = listOf(page, 'الفترات');
  await expect(periods).toHaveCount(12);
  for (const [i, month] of MONTHS.entries()) {
    const mm = String(i + 1).padStart(2, '0');
    const last = new Date(Date.UTC(2026, i + 1, 0)).getUTCDate();
    await expect(periods.nth(i)).toContainText(`${month} 2026`);
    await expect(periods.nth(i)).toContainText('مفتوحة');
    expect(data.periods[i]).toMatchObject({
      number: i + 1,
      start_date: `2026-${mm}-01`,
      end_date: `2026-${mm}-${last}`,
      status: 'open',
    });
    // The phone's card shows the number, name and status; the dates are in the table.
    if (isPhone()) continue;
    await expect(periods.nth(i)).toContainText(`01/${mm}/2026`);
    await expect(periods.nth(i)).toContainText(`${last}/${mm}/2026`);
  }
  await expectNoHorizontalScroll(page);
});

/** The row menu of a period (named by its number), opened; answers its items. */
async function periodMenu(number: number) {
  await page.getByRole('button', { name: `إجراءات ${number}`, exact: true }).click();
  return page.getByRole('menu');
}

test('January locks and February cannot be unlocked first', async () => {
  await expect(page).toHaveURL(/\/fiscal-years\/\d+$/);
  const yearId = new URL(page.url()).pathname.split('/')[2];
  const list = await get(page, `/api/v1/periods?filter[fiscal_year_id]=${yearId}`);
  const [jan, feb] = ((await list.json()) as { data: { id: number }[] }).data;
  const periods = listOf(page, 'الفترات');
  const january = periods.nth(0);
  const february = periods.nth(1);

  // Only the first open period can be locked (V-06): February has no action on the screen, and the
  // server refuses to lock it ahead of January.
  await expect(february.getByRole('button', { name: 'إجراءات 2', exact: true })).toHaveCount(0);
  await expectRefused(await write(`/api/v1/periods/${feb!.id}/lock`));

  const menu = await periodMenu(1);
  await expect(menu.getByRole('menuitem')).toHaveText(['إقفال']);
  await menu.getByRole('menuitem', { name: 'إقفال', exact: true }).click();
  const confirm = page.getByRole('alertdialog');
  await expect(confirm).toContainText('بعد الإقفال لا يُرحَّل ولا يُعتمد أي مستند بتاريخ من 01/01/2026 إلى 31/01/2026');
  const locked = await answer('POST', `/api/v1/periods/${jan!.id}/lock`, () => confirm.getByRole('button', { name: 'إقفال', exact: true }).click());
  expect(locked.status()).toBe(200);
  await expect(confirm).toBeHidden();
  await expect(january).toContainText('مقفلة');
  await expect(february).toContainText('مفتوحة');

  // January, the last locked period, offers "فتح"; February, open, offers "إقفال" and never "فتح".
  const janMenu = await periodMenu(1);
  await expect(janMenu.getByRole('menuitem')).toHaveText(['فتح']);
  await page.keyboard.press('Escape');
  await expect(janMenu).toBeHidden();
  const febMenu = await periodMenu(2);
  await expect(febMenu.getByRole('menuitem')).toHaveText(['إقفال']);
  await page.keyboard.press('Escape');
  await expect(febMenu).toBeHidden();

  // The unlock order on the server: with February locked too, January cannot be unlocked before it;
  // February is unlocked first, and the year is back to January alone locked.
  expect((await write(`/api/v1/periods/${feb!.id}/lock`)).status()).toBe(200);
  await expectRefused(await write(`/api/v1/periods/${jan!.id}/unlock`));
  expect((await write(`/api/v1/periods/${feb!.id}/unlock`)).status()).toBe(200);
  const after = await get(page, `/api/v1/periods?filter[fiscal_year_id]=${yearId}`);
  expect(((await after.json()) as { data: { status: string }[] }).data.map((p) => p.status)).toEqual(['locked', ...Array<string>(11).fill('open')]);

  // F2's next step: the users of S1-08.
  if (isPhone()) await page.getByRole('link', { name: 'العودة إلى السنوات المالية' }).click();
  await page.getByRole('link', { name: 'الخطوة التالية: المستخدمون' }).click();
  await expect(page).toHaveURL(/\/users$/);
  await expect(page.getByRole('heading', { level: 1, name: 'المستخدمون' })).toBeVisible();
  await expectArabicPage(page);
});

/** A `POST` of the API with the browser's session and its XSRF token (SB-06). */
async function write(path: string) {
  const cookie = (await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN');
  expect(cookie, 'the XSRF-TOKEN cookie of the session').toBeDefined();
  return page.request.post(path, { headers: { Accept: 'application/json', Referer: page.url(), 'X-XSRF-TOKEN': decodeURIComponent(cookie!.value) } });
}

/** V-06's refusal. */
async function expectRefused(response: Awaited<ReturnType<typeof write>>) {
  expect(response.status()).toBe(409);
  expect(((await response.json()) as { code: string }).code).toBe('period_lock_order');
}

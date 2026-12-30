import { expect, test, type Page } from '@playwright/test';
import { resetBackend } from '../e2e/support/backend';
import { emailOf, get, newFiscalYear, post, register } from '../e2e/support/page';
import { shoot } from './shoot';

// S3-06 Sales invoice form, part 1, against the real backend, walked as its user does: "جديد" on S3-05, the
// first save refused by empty fields, a customer made on S3-02 and brought back with what was typed kept, a
// dollar customer with its rate, the draft, a refused line, the leave question, the approval and its refusals,
// the draft's row on S3-05, a draft approved and one deleted elsewhere, a lost answer, the approval itself.
test.beforeAll(() => resetBackend());

const visible = (page: Page, text: string | RegExp) => page.getByText(text).filter({ visible: true }).first();
// A chosen party's code joins the box's name.
const picker = (page: Page, name: string) => page.getByRole('combobox', { name: new RegExp(`^${name}( |$)`) });
const cell = (page: Page, header: string, n: number) => page.getByRole(header === 'حساب الإيراد' ? 'combobox' : 'textbox', { name: `${header}، السطر ${n}`, exact: true });
const button = (page: Page, name: string) => page.getByRole('button', { name, exact: true });
const choose = async (page: Page, box: ReturnType<typeof picker>, text: string) => {
  await box.fill(text);
  await page.getByRole('option', { name: new RegExp(text) }).first().click();
};
const line = async (page: Page, n: number, [description, account, quantity, price]: string[]) => {
  await cell(page, 'البيان', n).fill(description!);
  await choose(page, cell(page, 'حساب الإيراد', n), account!);
  await cell(page, 'الكمية', n).fill(quantity!);
  await cell(page, 'سعر الوحدة', n).fill(price!);
};

test('review: S3-06 sales invoice form, part 1', async ({ page }, info) => {
  test.setTimeout(170_000);
  await register(page, emailOf('review', 'owner'));
  await newFiscalYear(page);
  const phone = info.project.name.startsWith('390');
  const still = (name: string) => page.screenshot({ path: `test-results/review/${process.env.REVIEW_STEP}/${name}-${info.project.name}.png`, animations: 'disabled' });
  const send = async (path: string, body: unknown) => {
    const answer = await post(page, path, body);
    expect(answer.ok(), `${path} ${await answer.text()}`).toBe(true);
    return (await answer.json()).data as { id: number };
  };
  const read = async (path: string) => (await (await get(page, path)).json()).data as { id: number; code: string }[];
  const currencies = await read('/api/v1/currencies');
  const usd = currencies.find((c) => c.code === 'USD')!.id;
  await send('/api/v1/partners', { code: 'C-001', name: 'شركة النور للمقاولات العامة والاستشارات الهندسية المحدودة', is_customer: true, is_supplier: false, tax_number: '562478913', address: 'رام الله، شارع الإرسال، عمارة النخيل، الطابق الثالث' });
  await send('/api/v1/partners', { code: 'C-002', name: 'Al-Quds International Trading & Contracting Ltd.', is_customer: true, is_supplier: false, currency_id: usd, tax_number: '562400117' });
  expect((await post(page, '/api/v1/exchange-rates', { currency_id: usd, rate_date: '2026-12-01', rate: '3.7055' })).ok()).toBe(true);

  // "جديد" on S3-05 opens the form on the customer.
  await page.goto('/sales-invoices');
  await page.getByRole('link', { name: /فاتورة مبيعات جديدة/ }).filter({ visible: true }).first().click();
  await expect(page).toHaveURL(/\/sales-invoices\/new$/);
  await expect(picker(page, 'العميل')).toBeFocused();
  await page.keyboard.press('Escape');
  await shoot(page, info, 'new');

  await button(page, 'حفظ كمسودة').click();
  await expect(visible(page, 'اختر العميل')).toBeVisible();
  await expect(picker(page, 'العميل')).toBeFocused();
  await page.keyboard.press('Escape');
  await shoot(page, info, 'refused-empty');

  // "عميل جديد" and back: what was typed stays, the new customer is chosen.
  await page.getByRole('textbox', { name: 'تاريخ الفاتورة' }).fill('28/12/2026');
  await line(page, 1, ['تركيب شبكة كهرباء للطابق الأول', '4101', '3', '333.33']);
  await picker(page, 'العميل').click();
  await expect(page.getByRole('option', { name: 'عميل جديد' })).toBeVisible();
  await still('customers');
  await page.getByRole('option', { name: 'عميل جديد' }).click();
  await expect(page).toHaveURL(/\/partners\/new\?kind=customer&returnTo=%2Fsales-invoices%2Fnew$/);
  await page.getByRole('textbox', { name: 'الرمز' }).fill('C-003');
  await page.getByRole('textbox', { name: 'الاسم', exact: true }).fill('صيدلية الشفاء');
  await button(page, 'حفظ').click();
  await expect(page).toHaveURL(/\/sales-invoices\/new$/);
  await expect(picker(page, 'العميل')).toHaveValue('صيدلية الشفاء');
  await expect(cell(page, 'سعر الوحدة', 1)).toHaveValue('333.33');
  await still('new-customer');

  // The dollar customer brings its currency and the rate of the date.
  await choose(page, picker(page, 'العميل'), 'C-002');
  await expect(page.getByRole('textbox', { name: 'سعر الصرف' })).toHaveValue('3.7055');
  await button(page, 'إضافة سطر').click();
  await line(page, 2, ['ساعات إشراف هندسي', '4101', '12.5', '40']);
  await page.getByRole('textbox', { name: 'ملاحظات' }).fill('التسليم في موقع العمل خلال أسبوعين من تاريخ الفاتورة.');
  await shoot(page, info, 'dollars');

  if (!phone) {
    // The owner's rule: every column of a document form in view at 1280, with no sideways scroll.
    const over = await page.getByRole('table', { name: 'سطور الفاتورة' }).evaluate((table) => {
      let most = 0;
      for (let box: HTMLElement | null = table.parentElement; box && box.tagName !== 'MAIN'; box = box.parentElement) most = Math.max(most, box.scrollWidth - box.clientWidth);
      return most;
    });
    expect(over).toBeLessThanOrEqual(0);
  }

  // Ctrl+S from a field: the draft's address, and the toast above the phone's bar.
  await cell(page, 'سعر الوحدة', 2).focus();
  await page.keyboard.press('Control+s');
  await expect(page).toHaveURL(/\/sales-invoices\/\d+\/edit$/);
  await expect(visible(page, 'تم حفظ المسودة')).toBeVisible();
  await still('saved');
  const id = Number(/\d+/.exec(new URL(page.url()).pathname)![0]);
  await shoot(page, info, 'draft');

  // Leaving with a change is asked.
  await cell(page, 'البيان', 2).fill('ساعات إشراف هندسي في الموقع');
  await page.goBack();
  await expect(page.getByRole('alertdialog')).toBeVisible();
  await shoot(page, info, 'leave');
  await page.keyboard.press('Escape');
  await expect(page.getByRole('alertdialog')).toBeHidden();

  // A date no year holds, a due date before the invoice, refused by the server beside their fields.
  await page.getByRole('textbox', { name: 'تاريخ الاستحقاق' }).fill('01/12/2026');
  await button(page, 'حفظ كمسودة').click();
  await expect(page.getByRole('textbox', { name: 'تاريخ الاستحقاق' })).toHaveAttribute('aria-invalid', 'true');
  await shoot(page, info, 'refused-date');
  await page.getByRole('textbox', { name: 'تاريخ الاستحقاق' }).fill('');

  // An account switched off since: the server's refusal beside its line, the focus in it.
  await page.route(`**/api/v1/invoices/${id}`, (route) =>
    route.request().method() === 'PUT'
      ? route.fulfill({ status: 422, json: { message: 'الحساب معطَّل ولا يقبل حركات جديدة', code: 'account_inactive', errors: { 'items.1.account_id': ['الحساب معطَّل ولا يقبل حركات جديدة'] } } })
      : route.fallback(),
  );
  await button(page, 'حفظ كمسودة').click();
  await expect(cell(page, 'حساب الإيراد', 2)).toBeFocused();
  // On the phone the refused line stands clear of the bar at the bottom, as the user sees it.
  await expect(cell(page, 'حساب الإيراد', 2)).toBeInViewport({ ratio: 1 });
  if (page.viewportSize()!.width < 768) {
    // Nor under the last save's toast, which stands above that bar: the refusal's words are read too.
    const words = (await page.locator('[data-region="lines"]').getByText('الحساب معطَّل').boundingBox())!;
    const toast = (await visible(page, 'تم حفظ المسودة').boundingBox({ timeout: 3000 }))!;
    expect(words.y + words.height).toBeLessThanOrEqual(toast.y);
  }
  await still('refused-line-screen');
  await shoot(page, info, 'refused-line');
  await page.unroute(`**/api/v1/invoices/${id}`);

  // "اعتماد" saves the change, then asks.
  await button(page, 'اعتماد').click();
  await expect(page.getByRole('alertdialog')).toBeVisible();
  await expect(page.getByRole('alertdialog').getByRole('button', { name: 'إلغاء' })).toBeFocused();
  await shoot(page, info, 'approve');
  // Its answer is lost before the server had it: the draft stays, and says so.
  await page.route('**/approve', (route) => route.abort());
  await page.getByRole('alertdialog').getByRole('button', { name: 'اعتماد' }).click();
  await expect(page.getByRole('alertdialog')).toBeHidden();
  await expect(page.getByRole('main').getByRole('alert')).toBeVisible();
  await shoot(page, info, 'approve-lost');
  await page.unroute('**/approve');

  // The draft's row on S3-05 opens it again; the menu holds its delete.
  await page.goto('/sales-invoices');
  await page.locator('tbody tr, li').filter({ hasText: 'Al-Quds', visible: true }).first().getByText('Al-Quds').first().click();
  await expect(page).toHaveURL(new RegExp(`/sales-invoices/${id}/edit$`));
  await button(page, 'المزيد').click();
  await page.getByRole('menuitem', { name: 'حذف المسودة' }).click();
  await expect(page.getByRole('alertdialog')).toBeVisible();
  await shoot(page, info, 'delete');
  await page.keyboard.press('Escape');

  // The approval: the number, in the toast over S3-09.
  await button(page, 'اعتماد').click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'اعتماد' }).click();
  await expect(page).toHaveURL(new RegExp(`/invoices/${id}$`));
  await expect(visible(page, /تم اعتماد الفاتورة/)).toBeVisible();
  await still('approved');

  // A save whose answer is lost after the server saved, then again: one draft.
  await page.goto('/sales-invoices/new');
  await choose(page, picker(page, 'العميل'), 'C-001');
  await line(page, 1, ['بضاعة متنوعة', '4101', '1', '1250.50']);
  await shoot(page, info, 'customer');
  await page.route('**/api/v1/invoices', async (route) => {
    if (route.request().method() !== 'POST') return route.fallback();
    await route.fetch();
    await route.abort();
  });
  await button(page, 'حفظ كمسودة').click();
  await expect(page.getByRole('main').getByRole('alert')).toBeVisible();
  await shoot(page, info, 'lost');
  await page.unroute('**/api/v1/invoices');
  await button(page, 'حفظ كمسودة').click();
  await expect(page).toHaveURL(/\/sales-invoices\/\d+\/edit$/);
  expect(await read('/api/v1/invoices?filter[type]=sales&filter[status]=draft')).toHaveLength(1);

  // Deleted by another user while open: what was typed stays.
  const second = Number(/\d+/.exec(new URL(page.url()).pathname)![0]);
  await cell(page, 'البيان', 1).fill('بضاعة متنوعة، الدفعة الثانية');
  const xsrf = decodeURIComponent((await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')!.value);
  expect((await page.request.delete(`/api/v1/invoices/${second}`, { headers: { Accept: 'application/json', Referer: page.url(), 'X-XSRF-TOKEN': xsrf } })).ok()).toBe(true);
  await button(page, 'حفظ كمسودة').click();
  await expect(visible(page, /حُذفت هذه المسودة/)).toBeVisible();
  await shoot(page, info, 'gone');
  await button(page, 'حفظ كمسودة').click();
  await expect(page).not.toHaveURL(new RegExp(`/${second}/edit$`));
  await expect(page).toHaveURL(/\/sales-invoices\/\d+\/edit$/);

  // Approved by another user while open: S3-09 opens and says who.
  const third = Number(/\d+/.exec(new URL(page.url()).pathname)![0]);
  await cell(page, 'الكمية', 1).fill('2');
  await send(`/api/v1/invoices/${third}/approve`, {});
  await button(page, 'حفظ كمسودة').click();
  await expect(page).toHaveURL(new RegExp(`/invoices/${third}$`));

  await page.route('**/api/v1/currencies*', () => new Promise(() => {}));
  await page.goto('/sales-invoices/new');
  await expect(page.locator('[aria-busy=true]').first()).toBeVisible();
  await shoot(page, info, 'loading');
});

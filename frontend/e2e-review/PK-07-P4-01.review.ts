import { execFileSync } from 'node:child_process';
import { expect, test, type Page } from '@playwright/test';
import { resetBackend } from '../e2e/support/backend';
import { emailOf, get, newFiscalYear, post, register } from '../e2e/support/page';
import { shoot } from './shoot';

// S3-05 Sales invoices list against the real backend: invoices of every state made through the API (a draft,
// approved, overdue, in dollars and dinars, cancelled by a whole return), then the list on the shell's year,
// December against November, the bulk bar and its report, the row menu, the question, the empty lists, a
// refused range, a failed load and the skeleton. A paid amount comes only from a receipt voucher, which
// PK-08 builds: the two paid states are written into the review database, as PK-08 will leave them.
test.beforeAll(() => resetBackend());

type Named = { id: number; code: string; is_base?: boolean };

async function invoices(page: Page) {
  const list = async (path: string) => (await (await get(page, path)).json()).data as Named[];
  const account_id = (await list('/api/v1/accounts?filter[postable]=1&per_page=100')).find((a) => a.code === '4101')!.id;
  const currencies = await list('/api/v1/currencies');
  const currency = (code: string) => currencies.find((c) => c.code === code)!.id;
  const [tax] = await list('/api/v1/taxes');
  const [branch] = await list('/api/v1/branches');
  const send = async (path: string, body: unknown) => {
    const answer = await post(page, path, body);
    expect(answer.ok(), `${path} ${await answer.text()}`).toBe(true);
    return (await answer.json()).data as { id: number; number: string; items: { id: number; quantity: string }[] };
  };
  const names = ['شركة النور للمقاولات العامة والاستشارات الهندسية المحدودة', 'مؤسسة الضياء للأدوات الكهربائية', 'مطعم بيت جدّي', 'صيدلية الشفاء', 'شركة الأمل للتجارة العامة', 'Al-Quds International Trading & Contracting Ltd.'];
  const parties: number[] = [];
  for (const [n, name] of names.entries()) parties.push((await send('/api/v1/partners', { code: `C-00${n + 1}`, name, is_customer: true, is_supplier: false })).id);

  const draft = (party: number, invoice_date: string, due_date: string | null, unit_price: string, extra: Record<string, unknown> = {}) =>
    send('/api/v1/invoices', {
      type: 'sales',
      partner_id: parties[party],
      branch_id: branch.id,
      invoice_date,
      due_date,
      currency_id: currency('ILS'),
      prices_include_tax: false,
      items: [{ description: 'بضاعة', account_id, quantity: '1', unit_price, tax_id: tax?.id ?? null }],
      ...extra,
    });
  const approved = async (...args: Parameters<typeof draft>) => send(`/api/v1/invoices/${(await draft(...args)).id}/approve`, {});

  await approved(1, '2026-11-08', '2026-11-22', '1850.00');
  const paid = await approved(3, '2026-11-15', '2026-12-15', '640.00');
  const part = await approved(0, '2026-11-20', '2026-12-10', '125400.00');
  const returned = await approved(2, '2026-12-01', '2026-12-31', '310.00');
  await approved(5, '2026-12-05', '2027-01-05', '2400.00', { currency_id: currency('USD'), exchange_rate: '3.7055' });
  await approved(1, '2026-12-09', '2027-01-09', '975.250', { currency_id: currency('JOD'), exchange_rate: '5.2250' });
  await approved(2, '2026-12-14', '2026-12-28', '1160.00');
  await approved(0, '2026-12-18', '2027-01-17', '18250.50');
  await draft(3, '2026-12-22', null, '430.00');
  await draft(4, '2026-12-27', '2027-01-26', '7600.00');

  const [item] = ((await (await get(page, `/api/v1/invoices/${returned.id}`)).json()).data as typeof returned).items;
  const back = await send('/api/v1/invoices', { type: 'sales_return', original_invoice_id: returned.id, invoice_date: '2026-12-03', items: [{ original_item_id: item.id, quantity: item.quantity }] });
  await send(`/api/v1/invoices/${back.id}/approve`, {});
  const sql = `UPDATE invoices SET status='paid', paid_amount=total WHERE id=${paid.id}; UPDATE invoices SET status='partially_paid', paid_amount=40000 WHERE id=${part.id};`;
  execFileSync('mysql', ['-uapp', '-papp', '-h127.0.0.1', process.env.DB_DATABASE!, '-e', sql], { stdio: 'pipe' });
}

const DECEMBER = '/sales-invoices?filter[date_from]=2026-12-01&filter[date_to]=2026-12-31&filter[branch_id]=';
const visible = (page: Page, text: string) => page.getByText(text).filter({ visible: true }).first();
const row = (page: Page, text: string) => page.locator('tbody tr, li').filter({ hasText: text, visible: true }).first();
const drafts = async (page: Page) => {
  for (const name of ['صيدلية الشفاء', 'شركة الأمل للتجارة العامة']) await row(page, name).filter({ hasText: 'مسودة' }).getByRole('checkbox').click();
};

test('review: S3-05 sales invoices list', async ({ page }, info) => {
  test.setTimeout(150_000);
  await register(page, emailOf('review', 'owner'));
  await newFiscalYear(page);
  await invoices(page);
  const phone = info.project.name.startsWith('390');

  await page.goto('/sales-invoices');
  await expect(visible(page, 'SI-2026-00001')).toBeVisible();
  await expect(page.getByRole('group', { name: 'إحصاءات القائمة' })).toBeVisible();
  await shoot(page, info, 'list');

  if (!phone) {
    // Part 2: the number, the state and the three amounts are in view at 1280 without a sideways scroll.
    const cut = await page.locator('table').evaluate((table) => {
      const box = table.parentElement!;
      return { over: box.scrollWidth - box.clientWidth, heads: [...table.querySelectorAll('thead th')].map((th) => `${th.textContent} ${Math.round(th.getBoundingClientRect().width)}`) };
    });
    console.log(info.project.name, JSON.stringify(cut));
    expect(cut.over).toBeLessThanOrEqual(0);
    await page.setViewportSize({ width: 1920, height: 900 });
    await expect(page.getByRole('columnheader', { name: 'الفرع' })).toBeVisible();
    await shoot(page, info, 'wide-1920');
    await page.setViewportSize({ width: 1280, height: 800 });
  }

  await page.goto(DECEMBER);
  await expect(visible(page, 'عن الفترة السابقة')).toBeVisible();
  await expect(visible(page, 'SI-2026-00008')).toBeVisible();
  await shoot(page, info, 'december');

  await row(page, 'SI-2026-00007').getByRole('button', { name: /^إجراءات/ }).click();
  await expect(page.getByRole('menuitem', { name: 'إنشاء مرتجع' })).toBeVisible();
  await page.screenshot({ path: `test-results/review/${process.env.REVIEW_STEP}/menu-${info.project.name}.png`, animations: 'disabled' });
  await page.keyboard.press('Escape');

  await row(page, 'صيدلية الشفاء').getByRole('button', { name: /^إجراءات/ }).click();
  await page.getByRole('menuitem', { name: 'حذف' }).click();
  await expect(page.getByRole('alertdialog')).toBeVisible();
  await shoot(page, info, 'delete');
  await page.keyboard.press('Escape');
  await expect(page.getByRole('alertdialog')).toBeHidden();

  await drafts(page);
  await expect(page.getByRole('toolbar', { name: 'إجراءات على الصفوف المحددة' })).toBeVisible();
  await page.screenshot({ path: `test-results/review/${process.env.REVIEW_STEP}/bulk-${info.project.name}.png`, animations: 'disabled' });
  // One of the two is refused: the bar keeps its name and the server's message.
  let first = true;
  await page.route('**/api/v1/invoices/*', async (route) => {
    if (route.request().method() !== 'DELETE' || !first) return route.fallback();
    first = false;
    return route.fulfill({ status: 409, json: { message: 'هذا المستند ليس مسودة', code: 'document_not_draft' } });
  });
  await page.getByRole('button', { name: 'حذف المسودات' }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'حذف المسودات' }).click();
  await expect(page.getByText('تمّ 1، وتعذّر 1')).toBeVisible();
  await page.screenshot({ path: `test-results/review/${process.env.REVIEW_STEP}/report-${info.project.name}.png`, animations: 'disabled' });

  // The draft left is approved meanwhile, so the list of drafts empties: the report stays under it, and the
  // toast of an export that failed stands clear of the report on a phone (elsewhere it keeps its corner).
  const [left] = (await (await get(page, '/api/v1/invoices?filter[type]=sales&filter[status]=draft')).json()).data as { id: number }[];
  await page.goto(`${DECEMBER}&filter[status]=draft`);
  await page.locator('tbody tr, li').filter({ hasText: 'مسودة', visible: true }).getByRole('checkbox').click();
  expect((await post(page, `/api/v1/invoices/${left.id}/approve`, {})).ok()).toBe(true);
  await page.getByRole('button', { name: 'حذف المسودات' }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'حذف المسودات' }).click();
  await expect(page.getByText('لا فواتير تطابق هذه التصفية')).toBeVisible();
  const bar = page.getByRole('toolbar', { name: 'إجراءات على الصفوف المحددة' });
  await expect(bar).toContainText('تمّ 0، وتعذّر 1');
  await page.route('**/api/v1/invoices/export?*', (route) => route.fulfill({ status: 500, json: { message: '', code: 'server_error' } }));
  await page.getByRole('button', { name: 'تصدير' }).click();
  const toast = page.getByRole('region', { name: /^الإشعارات/ }).locator('ol > *');
  await expect(toast).toBeVisible();
  await expect.poll(() => toast.evaluate((element) => element.getAnimations({ subtree: true }).some((a) => a.playState === 'running'))).toBe(false);
  await page.evaluate((on) => document.documentElement.classList.toggle('dark', on), info.project.use.colorScheme === 'dark');
  const [toastBox, barBox] = [(await toast.boundingBox())!, (await bar.boundingBox())!];
  await page.screenshot({ path: `test-results/review/${process.env.REVIEW_STEP}/report-empty-${info.project.name}.png`, animations: 'disabled' });
  const apart = toastBox.y + toastBox.height <= barBox.y || barBox.y + barBox.height <= toastBox.y || toastBox.x + toastBox.width <= barBox.x || barBox.x + barBox.width <= toastBox.x;
  if (phone) expect(apart, 'the toast covers the report').toBe(true);
  const clear = (await page.locator('main').getByRole('button', { name: 'مسح التصفية' }).last().boundingBox())!;
  const after = (await bar.boundingBox())!;
  expect(clear.y + clear.height, 'the report covers what the empty list says').toBeLessThanOrEqual(after.y);

  await page.goto('/sales-invoices?filter[date_from]=2026-01-01&filter[date_to]=2026-01-31&filter[branch_id]=');
  await expect(page.getByText('لا فواتير مبيعات في هذه الفترة')).toBeVisible();
  await shoot(page, info, 'empty');

  await page.goto('/sales-invoices?search=zzz');
  await expect(page.getByText('لا فواتير تطابق هذه التصفية')).toBeVisible();
  await shoot(page, info, 'no-match');

  await page.goto('/sales-invoices?filter[date_from]=2026-12-31&filter[date_to]=2026-12-01&filter[branch_id]=');
  await expect(page.getByText('صحّح التصفية أعلاه لعرض القائمة')).toBeVisible();
  await shoot(page, info, 'refused-range');

  await page.route('**/api/v1/invoices?*', (route) => route.fulfill({ status: 500, json: { message: 'حدث خطأ غير متوقع' } }));
  await page.goto(DECEMBER);
  await expect(page.getByRole('button', { name: 'إعادة المحاولة' })).toBeVisible();
  await shoot(page, info, 'error');
  await page.unroute('**/api/v1/invoices?*');

  await page.route('**/api/v1/invoices?*', () => new Promise(() => {}));
  await page.goto(DECEMBER);
  await expect(page.locator('[aria-busy=true]').first()).toBeVisible();
  await shoot(page, info, 'loading');
});

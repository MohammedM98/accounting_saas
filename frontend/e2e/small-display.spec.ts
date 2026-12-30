import { expect, test, type Page } from '@playwright/test';
import { resetBackend } from './support/backend';
import { emailOf, expectNoHorizontalScroll, field, get, newFiscalYear, post, register, sidebar } from './support/page';

// UI-FX-11, at both widths against the real backend: the toast of a save covers neither the button of the
// sidebar nor the main action of what is open (the bar at the foot of a phone's form, a page's header, a
// dialog's footer), and a document number inside a text of ours stays on one line.
test.beforeAll(() => resetBackend());

// A dialog hides the rest of the page from roles, the toasts too, though they still show over it.
const toast = (page: Page, message: string) => page.getByRole('region', { name: /^الإشعارات/, includeHidden: true }).locator('ol > *').filter({ hasText: message });

/** The toast shows, still and whole on the screen, and no control the user needs next lies under it. */
async function expectClear(page: Page, message: string) {
  await expect(toast(page, message)).toBeVisible();
  await expect
    .poll(() =>
      toast(page, message).evaluate((element) => {
        const box = element.getBoundingClientRect();
        if (element.getAnimations({ subtree: true }).some((a) => a.playState === 'running')) return ['moving'];
        if (box.top < 0 || box.bottom > window.innerHeight || box.left < 0 || box.right > window.innerWidth) return ['off the screen'];
        const next = document.querySelectorAll('[aria-label="فتح القائمة"], [data-main-action] :is(button, a), [data-region=bottom-bar] button, body:not(:has([role=alertdialog])) [role=dialog] button, [role=alertdialog] button');
        return [...next]
          .filter((control) => {
            const at = control.getBoundingClientRect();
            return at.width > 0 && at.left < box.right && at.right > box.left && at.top < box.bottom && at.bottom > box.top;
          })
          .map((control) => control.getAttribute('aria-label') ?? control.textContent);
      }),
    )
    .toEqual([]);
}

test('the toast covers neither the menu button nor the main action', async ({ page }) => {
  // S1-12 after a registration: the form's bar is at the foot of a phone's screen.
  await register(page, emailOf('small', 'owner'));
  await expectClear(page, 'تم إنشاء الشركة');
  await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
  await expectClear(page, 'تم إنشاء الشركة');
  await page.evaluate(() => window.scrollTo(0, 0));
  // The menu opens while the toast is there.
  await (await sidebar(page)).getByRole('link', { name: 'الفروع', exact: true }).click();
  await expect(toast(page, 'تم إنشاء الشركة')).toBeVisible();

  // S1-11: the main action in the page's header, then the dialog it opens, a whole screen on a phone.
  await page.getByRole('button', { name: 'فرع جديد' }).click();
  await field(page, 'الرمز').fill('02');
  await field(page, 'الاسم').fill('نابلس');
  await page.getByRole('dialog').getByRole('button', { name: 'حفظ', exact: true }).click();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  const saved = await toast(page, 'نابلس').or(toast(page, 'الفرع')).first().innerText();
  await expectClear(page, saved.trim());
  await page.getByRole('button', { name: 'فرع جديد' }).click();
  await expect(page.getByRole('dialog')).toBeVisible();
  await expectClear(page, saved.trim());
  // A question in the middle of the screen, over the dialog.
  await field(page, 'الرمز').fill('03');
  await page.getByRole('dialog').getByRole('button', { name: 'إلغاء' }).click();
  await expect(page.getByRole('alertdialog')).toBeVisible();
  await expectClear(page, saved.trim());
  await page.getByRole('button', { name: 'ترك التغييرات' }).click();
  await expect(page.getByRole('dialog', { includeHidden: true })).toHaveCount(0);
  // The phone's filters are a sheet with its button at the foot.
  if (test.info().project.name !== 'phone') return;
  await page.getByRole('button', { name: 'تصفية' }).click();
  await expect(page.getByRole('dialog')).toBeVisible();
  await expectClear(page, saved.trim());
});

test('a document number inside a text stays on one line', async ({ page }) => {
  await register(page, emailOf('number', 'owner'));
  await newFiscalYear(page);
  const accounts = (await (await get(page, '/api/v1/accounts?filter[postable]=1&filter[exclude_reserved]=1&per_page=100')).json()).data as { id: number; code: string; currency: { id: number } | null }[];
  const currency = ((await (await get(page, '/api/v1/currencies')).json()).data as { id: number; is_base: boolean }[]).find((c) => c.is_base)!.id;
  const [cash, sales] = ['11', '4'].map((code) => accounts.find((a) => a.currency === null && a.code.startsWith(code))!.id);
  const saved = await post(page, '/api/v1/journal-entries', {
    entry_date: '2026-03-05',
    description: 'فاتورة مبيعات SI-2026-00001 لشركة النور للتجارة والتوريدات SI-2026-00002',
    lines: [
      { account_id: cash, currency_id: currency, debit: '100.00', credit: null },
      { account_id: sales, currency_id: currency, debit: null, credit: '100.00' },
    ],
  });
  expect(saved.status()).toBe(201);
  const id = (await saved.json()).data.id as number;
  expect((await post(page, `/api/v1/journal-entries/${id}/post`, {})).status()).toBe(200);
  const reversal = await post(page, `/api/v1/journal-entries/${id}/reverse`, { entry_date: '2026-03-05', description: 'عكس القيد JV-2026-00001' });
  expect(reversal.status()).toBe(201);

  // The two views (the information, the lines, the banners), the list's cards and the ledger's.
  const paths = [
    `/journal-entries/${id}`,
    `/journal-entries/${(await reversal.json()).data.id}`,
    '/journal-entries?filter[date_from]=2026-03-01&filter[date_to]=2026-03-31&filter[branch_id]=',
    `/reports/general-ledger?account_id=${cash}&date_from=2026-03-01&date_to=2026-03-31`,
  ];
  // 320 is the narrowest phone: a number still goes to a line of its own rather than widen the page.
  for (const width of test.info().project.name === 'phone' ? [390, 320] : [1440]) {
    await page.setViewportSize({ width, height: 844 });
    for (const path of paths) {
      await page.goto(path);
      await expect(page.locator('main').getByText(/(SI|JV)-2026-0000/).filter({ visible: true }).first()).toBeVisible();
      const broken = await page.locator('main').evaluate((main) => {
        const texts = document.createTreeWalker(main, NodeFilter.SHOW_TEXT);
        const found: string[] = [];
        while (texts.nextNode()) {
          const node = texts.currentNode as Text;
          for (const match of node.data.matchAll(/[A-Z]{2}-\d{4}-\d{5}/g)) {
            const range = document.createRange();
            range.setStart(node, match.index);
            range.setEnd(node, match.index + match[0].length);
            if (new Set([...range.getClientRects()].map((r) => Math.round(r.top))).size > 1) found.push(node.data);
          }
        }
        return found;
      });
      expect(broken, `${path} at ${width}`).toEqual([]);
      await expectNoHorizontalScroll(page);
    }
  }
});

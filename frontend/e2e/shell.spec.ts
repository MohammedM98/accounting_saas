/// <reference lib="dom" />
import { expect, test, type Page } from '@playwright/test';
import { accounting, allSections, cash, purchases, reports, sales, sidebar } from './support/page';

// PK-00-P6-02: the shell (S1-06) and the error pages (S1-14) in a browser, on a mocked API. The
// real routes have no MSW (it answers on the dev pages only), so `page.route` answers
// `GET /api/v1/me` (and the shell's `GET /api/v1/branches` and `GET /api/v1/fiscal-years`). The answers follow src/test/mocks/me.ts, with the abilities of conventions C5
// written out here: that file imports through `@/`, which the e2e tsconfig does not resolve.

const dataEntry = ['invoices.create', 'invoices.approve', 'vouchers.create', 'vouchers.post', 'cheques.manage', 'partners.view', 'invoices.view', 'vouchers.view', 'cheques.view'];
const viewer = ['accounts.view', 'journal.view', 'partners.view', 'invoices.view', 'vouchers.view', 'cheques.view', 'reports.view'];
const accountant = [
  ...new Set([
    'audit.view', 'data.import', 'accounts.manage', 'cost-centers.manage', 'currencies.manage', 'periods.manage', 'periods.lock', 'taxes.manage',
    'cash-accounts.manage', 'journal.create', 'journal.post', 'journal.reverse', 'vouchers.reverse', 'partners.manage', ...dataEntry, ...viewer,
  ]),
];
const owner = ['users.manage', 'roles.view', 'branches.manage', 'settings.manage', 'subscription.manage', 'data.export', ...accountant];

function companyMe(id: number, key: string, name_ar: string, abilities: string[], extra: object = {}) {
  return {
    data: {
      user: {
        id, name: name_ar, email: `${key}@example.test`, phone: null, branch_id: null, is_owner: key === 'owner',
        is_platform_owner: false, email_verified_at: '2026-11-01T08:00:00.000000Z', two_factor_enabled: false, role: { key, name_ar },
      },
      abilities,
      company: { id: 1, name: 'شركة النور للتجارة', base_currency_code: 'ILS', timezone: 'Asia/Hebron', status: 'active' },
      subscription: null,
      read_only: false,
      require_two_factor: false,
      company_header: {
        name: 'شركة النور للتجارة', legal_name: null, tax_number: null, address: null, phone: null, email: null, has_logo: false,
      },
      ...extra,
    },
  };
}

const platformOwner = {
  data: {
    user: {
      id: 100, name: 'مالك المنصة', email: 'platform@example.test', phone: null, branch_id: null, is_owner: false,
      is_platform_owner: true, email_verified_at: '2026-01-01T08:00:00.000000Z', two_factor_enabled: true, role: null,
    },
    abilities: [],
    company: null,
    subscription: null,
    read_only: false,
    require_two_factor: false,
    company_header: null,
  },
};

const expired = {
  subscription: { status: 'expired', trial_ends_at: '2026-10-15T00:00:00.000000Z', current_period_ends_at: '2026-11-15T00:00:00.000000Z', ends_on: '2026-11-15', suspended_on: null, trial_days_left: 0 },
  read_only: true,
};

/** `GET /api/v1/me` answers `answer`, or the connection drops. */
async function signedIn(page: Page, answer: object | 'offline') {
  await page.route('**/api/v1/me', (route) => (answer === 'offline' ? route.abort('internetdisconnected') : route.fulfill({ json: answer })));
  // The branch switch reads the active branches (PK-03-P4-01); unanswered, the real backend's 401 would sign the user out.
  await page.route('**/api/v1/branches?*', (route) =>
    route.fulfill({ json: { data: [{ id: 1, code: 'MAIN', name: 'الفرع الرئيسي', address: null, phone: null, is_default: true, is_active: true }], meta: { page: 1, per_page: 100, total: 1 } } }),
  );
  // So does the year switch (PK-04-P4-04): a company with no year yet, so the switch shows the branch only.
  await page.route('**/api/v1/fiscal-years?*', (route) =>
    route.fulfill({ json: { data: [], meta: { next_year: { start_date: '2026-01-01', end_date: '2026-12-31', name: '2026' } } } }),
  );
  // And the home of data entry, the sales invoices (PK-07-P4-01): the currencies of its filter, and no invoice yet.
  await page.route('**/api/v1/currencies*', (route) =>
    route.fulfill({ json: { data: [{ id: 1, code: 'ILS', name_ar: 'شيكل' }], meta: { page: 1, per_page: 100, total: 1 } } }),
  );
  const figure = { value: '0.0000', previous: null, change: null };
  await page.route('**/api/v1/invoices?*', (route) =>
    route.fulfill({
      json: {
        data: [],
        meta: { page: 1, per_page: 25, total: 0, currency_code: 'ILS', stats: { count: { ...figure, value: 0 }, invoiced: figure, collected: figure, overdue: figure, overdue_count: { ...figure, value: 0 } } },
      },
    }),
  );
}

// The navigation of S1-06 part 1 that each role may open: the section headings in order, then the
// items in order. "Home" is the first item; the platform owner's one section has no heading.
const roles: { who: string; me: object; home: string; sections: string[]; items: string[] }[] = [
  {
    who: 'owner',
    me: companyMe(1, 'owner', 'مالك', owner),
    home: '/dashboard',
    sections: allSections,
    items: ['لوحة التحكم', ...sales, ...purchases, ...cash, 'الصناديق والحسابات البنكية', ...accounting, ...reports,
      'بيانات الشركة', 'المستخدمون', 'الأدوار والصلاحيات', 'الفروع', 'سجل التدقيق', 'الاشتراك', 'استيراد البيانات', 'تصدير البيانات'],
  },
  {
    who: 'accountant',
    me: companyMe(2, 'accountant', 'محاسب', accountant),
    home: '/dashboard',
    sections: allSections,
    items: ['لوحة التحكم', ...sales, ...purchases, ...cash, 'الصناديق والحسابات البنكية', ...accounting, ...reports, 'سجل التدقيق', 'استيراد البيانات'],
  },
  {
    // S1-06 part 8: no cash accounts, no accounting, reports or settings; home is the sales invoices.
    who: 'data_entry',
    me: companyMe(3, 'data_entry', 'مدخل بيانات', dataEntry),
    // On the shell's branch, "الكل" for a user without one, which the list writes into the address (S3-05).
    home: '/sales-invoices?filter%5Bbranch_id%5D=',
    sections: ['المبيعات', 'المشتريات', 'النقد والشيكات'],
    items: [...sales, ...purchases, ...cash],
  },
  {
    who: 'viewer',
    me: companyMe(4, 'viewer', 'مشاهد', viewer),
    home: '/dashboard',
    sections: ['المبيعات', 'المشتريات', 'النقد والشيكات', 'المحاسبة', 'التقارير'],
    items: ['لوحة التحكم', ...sales, ...purchases, ...cash, 'القيود اليومية', 'دفتر الأستاذ', 'شجرة الحسابات', ...reports],
  },
  { who: 'platform owner', me: platformOwner, home: '/platform', sections: [], items: ['نظرة عامة', 'الشركات', 'الباقات'] },
];

test('each role sees its sections and home', async ({ page }) => {
  for (const role of roles) {
    await page.unrouteAll();
    await signedIn(page, role.me);
    await page.goto('/');
    await expect(page, role.who).toHaveURL(role.home);
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    const home = role.items[0]!;
    await expect(page.getByRole('heading', { level: 1 }), role.who).toHaveText(home);

    const nav = await sidebar(page);
    await expect(nav.getByRole('heading', { level: 2 }), role.who).toHaveText(role.sections);
    await expect(nav.getByRole('link'), role.who).toHaveText(role.items);
    await expect(nav.getByRole('link', { name: home }), role.who).toHaveAttribute('aria-current', 'page');
  }
});

/** The variant's block: its heading has focus (S1-14 part 7), and its buttons are these, in order. */
async function variant(page: Page, heading: string, buttons: string[], timeout?: number) {
  const block = page.getByRole('region', { name: heading });
  await expect(block.getByRole('heading', { level: 1 })).toBeFocused({ timeout });
  await expect(block.locator('button, a')).toHaveText(buttons);
}

test('error variants show', async ({ page }) => {
  // 404: an unknown route, inside the shell.
  await signedIn(page, companyMe(4, 'viewer', 'مشاهد', viewer));
  await page.goto('/xyz');
  await variant(page, 'الصفحة غير موجودة', ['العودة', 'الصفحة الرئيسية']);
  await expect(page.getByRole('navigation', { name: 'القائمة الرئيسية' }).or(page.getByRole('button', { name: 'فتح القائمة' }))).toBeVisible();

  // 403: a viewer opens /users and /journal-entries/new by their URL (S1-06 and S1-14 part 8).
  for (const path of ['/users', '/journal-entries/new']) {
    await page.goto(path);
    await variant(page, 'لا تملك صلاحية لفتح هذه الصفحة', ['العودة', 'الصفحة الرئيسية']);
  }

  // Subscription expired: a form route of a read-only company, with the date it ended. Only the
  // owner (subscription.manage) gets "تجديد الاشتراك".
  await page.unrouteAll();
  await signedIn(page, companyMe(1, 'owner', 'مالك', owner, expired));
  await page.goto('/sales-invoices/new');
  await variant(page, 'انتهى الاشتراك: الشركة للقراءة فقط', ['تجديد الاشتراك', 'متابعة القراءة']);
  await expect(page.getByText('انتهى في 15/11/2026')).toBeVisible();
  await page.unrouteAll();
  await signedIn(page, companyMe(3, 'data_entry', 'مدخل بيانات', dataEntry, expired));
  await page.goto('/sales-invoices/new');
  await variant(page, 'انتهى الاشتراك: الشركة للقراءة فقط', ['متابعة القراءة']);

  // Offline: the shell's own GET /api/v1/me cannot reach the API, so the variant shows on a plain
  // page without the sidebar; "إعادة المحاولة" loads the shell once the connection is back.
  await page.unrouteAll();
  await signedIn(page, 'offline');
  await page.goto('/dashboard');
  // A failed connection is tried three times (app/providers.tsx), about 3 s, before the variant shows.
  await variant(page, 'لا يوجد اتصال بالإنترنت', ['إعادة المحاولة'], 15_000);
  await expect(page.getByRole('navigation', { name: 'القائمة الرئيسية' })).toHaveCount(0);
  await page.unrouteAll();
  await signedIn(page, companyMe(1, 'owner', 'مالك', owner));
  await page.getByRole('button', { name: 'إعادة المحاولة' }).click();
  await expect(page.getByRole('heading', { level: 1 })).toHaveText('لوحة التحكم');
});

test('SB-10 user text is never run as HTML', async ({ page }) => {
  // The DataTable on /dev/components reads the mocked API through the MSW worker, which page.route
  // never sees; the page's fetch is wrapped instead, so the first row's customer is the hostile name.
  const hostile = '<img src=x onerror=alert(1)>';
  await page.addInitScript((name) => {
    const fetch = window.fetch.bind(window);
    (window as unknown as { ran: boolean }).ran = false;
    window.alert = () => void ((window as unknown as { ran: boolean }).ran = true);
    window.fetch = async (input, init) => {
      const response = await fetch(input, init);
      const url = new URL(input instanceof Request ? input.url : String(input), location.href);
      if (url.pathname !== '/api/v1/dev/sales-invoices') return response;
      const body = await response.json();
      if (body.data?.[0]) body.data[0].partner.name = name;
      return new Response(JSON.stringify(body), { status: response.status, headers: response.headers });
    };
  }, hostile);
  const dialogs: string[] = [];
  page.on('dialog', (dialog) => {
    dialogs.push(dialog.message());
    void dialog.dismiss();
  });

  await page.goto('/dev/components');
  // DataTable's first example (PK-00-P4-15), named by its caption: a table, on a phone a card list.
  const table = page.getByRole('table', { name: 'فواتير المبيعات' }).or(page.getByRole('list', { name: 'فواتير المبيعات' })).first();
  await expect(table.getByText(hostile, { exact: true }).first()).toBeVisible();
  await expect(table.locator('img')).toHaveCount(0);
  // An image that failed to load has fired its onerror by now; give it a moment all the same.
  await page.waitForTimeout(500);
  expect(await page.evaluate(() => (window as unknown as { ran: boolean }).ran)).toBe(false);
  expect(dialogs).toEqual([]);
});

test('no horizontal scroll at 390', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  const pages: [object, string][] = [
    // The read-only banner is the widest the shell gets.
    [companyMe(1, 'owner', 'مالك', owner, expired), '/dashboard'],
    [companyMe(1, 'owner', 'مالك', owner, expired), '/sales-invoices/new'],
    [companyMe(4, 'viewer', 'مشاهد', viewer), '/users'],
    [companyMe(4, 'viewer', 'مشاهد', viewer), '/xyz'],
    [platformOwner, '/platform'],
  ];
  for (const [me, path] of pages) {
    await page.unrouteAll();
    await signedIn(page, me);
    await page.goto(path);
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    const widths = await page.evaluate(() => [document.documentElement.scrollWidth, document.documentElement.clientWidth]);
    expect(widths[0], path).toBeLessThanOrEqual(widths[1]!);
    // With the drawer open as well.
    await page.getByRole('button', { name: 'فتح القائمة' }).click();
    const drawer = page.getByRole('dialog');
    await expect(drawer.getByRole('navigation', { name: 'القائمة الرئيسية' })).toBeVisible();
    // Measured once the drawer has finished sliding in.
    await drawer.evaluate((el) => Promise.all(el.getAnimations({ subtree: true }).map((a) => a.finished)));
    const open = await page.evaluate(() => [document.documentElement.scrollWidth, document.documentElement.clientWidth]);
    expect(open[0], `${path} with the drawer open`).toBeLessThanOrEqual(open[1]!);
  }
});

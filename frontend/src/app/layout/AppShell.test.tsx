import { useQueryClient } from '@tanstack/react-query';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider, type RouteObject } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { navigation as fullPage } from '@/lib/api';
import { lastDays } from '@/lib/date';
import { can, type Me } from '@/lib/permissions';
import { meAnswers, type MeAnswer } from '@/test/mocks/me';
import { server } from '@/test/setup';
import { AppShell, useShellDefaults } from './AppShell';
import { homeOf } from './home';

// jsdom has no pointer capture and no scrolling into view; Radix Select and Dropdown call both.
beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});
afterEach(() => {
  localStorage.clear();
  vi.restoreAllMocks();
});

function open(path: string, routes: RouteObject[] = createRoutes()) {
  const router = createMemoryRouter(routes, { initialEntries: [path] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

function as(who: MeAnswer, change: (me: Me) => Me = (me) => me) {
  server.use(http.get('*/api/v1/me', () => HttpResponse.json({ data: change(structuredClone(meAnswers[who].data)) })));
}

const sidebar = async () => screen.findByRole('navigation', { name: 'القائمة الرئيسية' });

describe('the app shell', () => {
  it('a data-entry user sees sales, purchases and cash without cash accounts', async () => {
    as('data_entry');
    const router = open('/');

    const nav = await sidebar();
    // `/` sends the user home: the sales invoices list for data entry (screens S1, point 12).
    await waitFor(() => expect(router.state.location.pathname).toBe('/sales-invoices'));
    for (const section of ['المبيعات', 'المشتريات', 'النقد والشيكات']) {
      expect(within(nav).getByRole('button', { name: section })).toBeInTheDocument();
    }
    for (const section of ['المحاسبة', 'التقارير', 'الإعدادات']) {
      expect(within(nav).queryByRole('button', { name: section })).not.toBeInTheDocument();
    }
    expect(within(nav).getByRole('link', { name: 'السندات' })).toBeInTheDocument();
    expect(within(nav).queryByRole('link', { name: 'الصناديق والحسابات البنكية' })).not.toBeInTheDocument();
    expect(within(nav).queryByRole('link', { name: 'لوحة التحكم' })).not.toBeInTheDocument();
    await waitFor(() => expect(within(nav).getByRole('link', { name: 'فواتير المبيعات' })).toHaveAttribute('aria-current', 'page'));
  });

  it('each role gets its home page', () => {
    expect(homeOf(meAnswers.owner.data)).toBe('/dashboard');
    expect(homeOf(meAnswers.accountant.data)).toBe('/dashboard');
    expect(homeOf(meAnswers.viewer.data)).toBe('/dashboard');
    expect(homeOf(meAnswers.data_entry.data)).toBe('/sales-invoices');
    expect(homeOf(meAnswers.platform_owner.data)).toBe('/platform');
  });

  it('a viewer opening /journal-entries/new gets the 403 page', async () => {
    as('viewer');
    const writes = vi.fn();
    server.events.on('request:start', ({ request }) => {
      if (request.method !== 'GET') writes(request.url);
    });
    open('/journal-entries/new');

    expect(await screen.findByRole('heading', { name: 'لا تملك صلاحية لفتح هذه الصفحة' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'الصفحة الرئيسية' })).toHaveAttribute('href', '/dashboard');
    // The viewer still has the shell around the page, and nothing was sent to be saved.
    expect(await sidebar()).toBeInTheDocument();
    expect(writes).not.toHaveBeenCalled();
    server.events.removeAllListeners();
  });

  it('an expired subscription shows the banner and hides write buttons', async () => {
    as('read_only');
    open('/journal-entries/new');

    const banner = await screen.findByRole('status', { name: 'انتهى الاشتراك أو أُوقف: الشركة للقراءة فقط حتى التجديد' });
    expect(within(banner).getByRole('link', { name: 'تجديد الاشتراك' })).toHaveAttribute('href', '/subscription');
    // A form route of a read-only company shows the subscription-expired page, not the form.
    expect(screen.getByRole('heading', { name: 'انتهى الاشتراك: الشركة للقراءة فقط' })).toBeInTheDocument();

    // One place hides every write: `can` is false for each ability that writes, and the subscription
    // routes and export stay open (V-33). Reading stays open, so the screens stay in the sidebar.
    const me = meAnswers.read_only.data;
    for (const ability of ['journal.create', 'invoices.create', 'vouchers.post', 'users.manage', 'data.import'] as const) {
      expect(can(me, ability)).toBe(false);
    }
    for (const ability of ['subscription.manage', 'data.export', 'journal.view', 'reports.view', 'audit.view'] as const) {
      expect(can(me, ability)).toBe(true);
    }
    expect(can(meAnswers.owner.data, 'journal.create')).toBe(true);
    expect(within(await sidebar()).getByRole('link', { name: 'المستخدمون' })).toBeInTheDocument();
  });

  it('an expired subscription shows "تجديد الاشتراك" only to subscription.manage', async () => {
    as('accountant', (me) => ({ ...me, read_only: true, subscription: meAnswers.read_only.data.subscription }));
    open('/journal-entries');

    const banner = await screen.findByRole('status', { name: 'انتهى الاشتراك أو أُوقف: الشركة للقراءة فقط حتى التجديد' });
    expect(within(banner).queryByRole('link', { name: 'تجديد الاشتراك' })).not.toBeInTheDocument();
  });

  it('shows the trial and the unverified-email banners, and resends the link', async () => {
    as('owner', (me) => ({
      ...me,
      user: { ...me.user, email_verified_at: null },
      subscription: { status: 'trial', trial_ends_at: '2026-12-10T00:00:00.000000Z', current_period_ends_at: null, ends_on: '2026-12-10', suspended_on: null, trial_days_left: 11 },
    }));
    const resend = vi.fn();
    server.use(
      http.post('*/api/v1/email/verification-notification', () => {
        resend();
        return HttpResponse.json({ data: { sent: true } });
      }),
    );
    open('/dashboard');

    const [trial, unverified] = await screen.findAllByRole('status');
    expect(screen.getAllByRole('status')).toHaveLength(2);
    expect(trial).toHaveAccessibleName('تنتهي الفترة التجريبية بعد 11 يومًا');
    expect(unverified).toHaveAccessibleName('لم يُؤكَّد بريدك الإلكتروني بعد');
    if (!unverified) throw new Error('no unverified-email banner');
    fireEvent.click(within(unverified).getByRole('button', { name: 'إعادة إرسال رابط التحقق' }));
    expect(await within(unverified).findByText('تم إرسال الرابط')).toBeInTheDocument();
    expect(resend).toHaveBeenCalledTimes(1);
  });

  it('require_two_factor sends to the two-factor tab', async () => {
    as('owner', (me) => ({ ...me, require_two_factor: true }));
    const calls: string[] = [];
    server.events.on('request:start', ({ request }) => calls.push(new URL(request.url).pathname));
    const router = open('/sales-invoices');

    await waitFor(() => expect(router.state.location.pathname).toBe('/account/two-factor'));
    // Only the two-factor tab and "تسجيل الخروج": no navigation, no switches, no banners, no other call.
    expect(await screen.findByRole('button', { name: /سامر خليل/ })).toBeInTheDocument();
    expect(screen.queryByRole('navigation', { name: 'القائمة الرئيسية' })).not.toBeInTheDocument();
    expect(screen.queryByRole('status')).not.toBeInTheDocument();
    act(() => void router.navigate('/journal-entries'));
    await waitFor(() => expect(router.state.location.pathname).toBe('/account/two-factor'));
    expect(new Set(calls)).toEqual(new Set(['/api/v1/me']));
    server.events.removeAllListeners();
  });

  it('switching the branch sets the default filter', async () => {
    as('owner');
    function JournalEntries() {
      const defaults = useShellDefaults();
      return (
        <main>
          <output data-testid='filter'>{JSON.stringify(defaults.filters)}</output>
          <output data-testid='new-entry'>{String(defaults.branchId)}</output>
        </main>
      );
    }
    server.use(
      http.get('*/api/v1/branches', () =>
        HttpResponse.json({
          data: [
            { id: 1, code: 'MAIN', name: 'الفرع الرئيسي', address: null, phone: null, is_default: true, is_active: true },
            { id: 2, code: 'RAM', name: 'رام الله', address: null, phone: null, is_default: false, is_active: true },
          ],
          meta: { page: 1, per_page: 100, total: 2 },
        }),
      ),
    );
    open('/journal-entries', [{ element: <AppShell />, children: [{ path: '/journal-entries', element: <JournalEntries /> }] }]);

    const branch = await screen.findByRole('combobox', { name: 'الفرع' });
    expect(screen.getByTestId('filter')).toHaveTextContent('{}');
    fireEvent.keyDown(branch, { key: 'Enter' });
    fireEvent.click(screen.getByRole('option', { name: 'رام الله' }));

    expect(screen.getByTestId('filter')).toHaveTextContent('{"filter[branch_id]":"2"}');
    expect(screen.getByTestId('new-entry')).toHaveTextContent('2');
    // The year switch stays hidden while the company has no fiscal year (the default mock).
    expect(screen.queryByRole('combobox', { name: 'السنة المالية' })).not.toBeInTheDocument();
  });

  it('the branch switch lists the active branches', async () => {
    as('accountant', (me) => ({ ...me, user: { ...me.user, branch_id: 2, branch: { id: 2, name: 'رام الله' } } }));
    const reads: string[] = [];
    server.use(
      http.get('*/api/v1/branches', ({ request }) => {
        reads.push(new URL(request.url).search);
        return HttpResponse.json({
          data: [
            { id: 1, code: 'MAIN', name: 'الفرع الرئيسي', address: null, phone: null, is_default: true, is_active: true },
            { id: 2, code: 'RAM', name: 'رام الله', address: null, phone: null, is_default: false, is_active: true },
          ],
          meta: { page: 1, per_page: 100, total: 2 },
        });
      }),
    );
    open('/dashboard');

    // The user's own branch is the default choice (S1-06 part 2).
    const branch = await screen.findByRole('combobox', { name: 'الفرع' });
    expect(branch).toHaveTextContent('رام الله');
    fireEvent.keyDown(branch, { key: 'Enter' });
    expect(screen.getAllByRole('option').map((option) => option.textContent)).toEqual(['كل الفروع', 'الفرع الرئيسي', 'رام الله']);
    // One read of the active branches (decision 74); no year switch before the first fiscal year.
    expect(reads).toEqual([`?${new URLSearchParams({ 'filter[is_active]': '1', per_page: '100', sort: 'name' })}`]);
    expect(screen.queryByRole('combobox', { name: 'السنة المالية' })).not.toBeInTheDocument();
  });

  it('the year switch lists the years, newest first', async () => {
    as('accountant');
    const today = lastDays(1, 'Asia/Hebron').to;
    const calendar = Number(today.slice(0, 4));
    const year = (id: number, at: number, status: 'open' | 'closed') => ({
      id,
      name: String(at),
      start_date: `${at}-01-01`,
      end_date: `${at}-12-31`,
      status,
      closed_at: null,
      closed_by: null,
      closing_entry: null,
    });
    const reads: URLSearchParams[] = [];
    server.use(
      http.get('*/api/v1/fiscal-years', ({ request }) => {
        reads.push(new URL(request.url).searchParams);
        // As the server sorts them by default (-start_date): next year first, though today is in this one.
        const data = [year(4, calendar + 1, 'open'), year(3, calendar, 'open'), year(2, calendar - 1, 'closed')];
        return HttpResponse.json({ data, meta: { page: 1, per_page: 100, total: 3, next_year: { name: '', start_date: '', end_date: '' } } });
      }),
    );
    function Defaults() {
      return <output data-testid='filter'>{JSON.stringify(useShellDefaults())}</output>;
    }
    open('/journal-entries', [{ element: <AppShell />, children: [{ path: '/journal-entries', element: <Defaults /> }] }]);

    // The year that contains today is the default (S1-06 part 2), and every list opens dated within it.
    const select = await screen.findByRole('combobox', { name: 'السنة المالية' });
    expect(select).toHaveTextContent(String(calendar));
    const defaults = () => JSON.parse(screen.getByTestId('filter').textContent!) as { yearId: number; filters: Record<string, string> };
    expect(defaults().yearId).toBe(3);
    expect(defaults().filters).toMatchObject({ 'filter[date_from]': `${calendar}-01-01`, 'filter[date_to]': `${calendar}-12-31` });
    fireEvent.keyDown(select, { key: 'Enter' });
    expect(screen.getAllByRole('option').map((option) => option.textContent)).toEqual([String(calendar + 1), String(calendar), String(calendar - 1)]);
    fireEvent.click(screen.getByRole('option', { name: String(calendar - 1) }));
    expect(defaults().yearId).toBe(2);
    expect(defaults().filters).toMatchObject({ 'filter[date_from]': `${calendar - 1}-01-01`, 'filter[date_to]': `${calendar - 1}-12-31` });
    // One read of the years, all of them on one page.
    expect(reads.map((q) => q.get('per_page'))).toEqual(['100']);
  });

  it('the switch waits for the years when the branches answer first', async () => {
    as('accountant');
    let answer!: () => void;
    const answered = new Promise<void>((resolve) => (answer = resolve));
    const year = { id: 3, name: '2026', start_date: '2026-01-01', end_date: '2026-12-31', status: 'open', closed_at: null, closed_by: null, closing_entry: null };
    server.use(
      http.get('*/api/v1/fiscal-years', async () => {
        await answered;
        return HttpResponse.json({ data: [year], meta: { page: 1, per_page: 100, total: 1, next_year: { name: '', start_date: '', end_date: '' } } });
      }),
    );
    open('/dashboard');
    await sidebar();
    // The branches have answered (the default mock); the branch select still waits for the years.
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(screen.queryByRole('combobox', { name: 'الفرع' })).toBeNull();
    answer();
    expect(await screen.findByRole('combobox', { name: 'الفرع' })).toBeInTheDocument();
    expect(screen.getByRole('combobox', { name: 'السنة المالية' })).toHaveTextContent('2026');
  });

  it('a picked year that is deleted since gives way to the default year', async () => {
    as('accountant');
    const today = lastDays(1, 'Asia/Hebron').to;
    const calendar = Number(today.slice(0, 4));
    const year = (id: number, at: number) => ({ id, name: String(at), start_date: `${at}-01-01`, end_date: `${at}-12-31`, status: 'open', closed_at: null, closed_by: null, closing_entry: null });
    let data = [year(4, calendar + 1), year(3, calendar)];
    server.use(http.get('*/api/v1/fiscal-years', () => HttpResponse.json({ data, meta: { page: 1, per_page: 100, total: data.length, next_year: { name: '', start_date: '', end_date: '' } } })));
    function Defaults() {
      const queryClient = useQueryClient();
      return (
        <main>
          <output data-testid='year'>{String(useShellDefaults().yearId)}</output>
          <button type='button' onClick={() => void queryClient.invalidateQueries({ queryKey: ['fiscal-years'] })}>
            read again
          </button>
        </main>
      );
    }
    open('/journal-entries', [{ element: <AppShell />, children: [{ path: '/journal-entries', element: <Defaults /> }] }]);

    const select = await screen.findByRole('combobox', { name: 'السنة المالية' });
    fireEvent.keyDown(select, { key: 'Enter' });
    fireEvent.click(screen.getByRole('option', { name: String(calendar + 1) }));
    expect(screen.getByTestId('year')).toHaveTextContent('4');
    // The next year is deleted on S2-04: the switch and the defaults both go back to this year.
    data = [year(3, calendar)];
    fireEvent.click(screen.getByRole('button', { name: 'read again' }));
    await waitFor(() => expect(screen.getByTestId('year')).toHaveTextContent('3'));
    expect(screen.getByRole('combobox', { name: 'السنة المالية' })).toHaveTextContent(String(calendar));
  });

  it('with no year containing today, the year switch opens on the latest open year', async () => {
    as('accountant');
    const year = (id: number, at: number, status: 'open' | 'closed') => ({ id, name: String(at), start_date: `${at}-01-01`, end_date: `${at}-12-31`, status, closed_at: null, closed_by: null, closing_entry: null });
    server.use(
      http.get('*/api/v1/fiscal-years', () =>
        HttpResponse.json({ data: [year(9, 1999, 'closed'), year(8, 1998, 'open'), year(7, 1997, 'open')], meta: { page: 1, per_page: 100, total: 3, next_year: { name: '', start_date: '', end_date: '' } } }),
      ),
    );
    open('/dashboard');
    expect(await screen.findByRole('combobox', { name: 'السنة المالية' })).toHaveTextContent('1998');
  });

  it("a user whose own branch was switched off starts on all branches, not on the missing one", async () => {
    as('accountant', (me) => ({ ...me, user: { ...me.user, branch_id: 2, branch: { id: 2, name: 'رام الله' } } }));
    function Defaults() {
      return <output data-testid='filter'>{JSON.stringify(useShellDefaults().filters)}</output>;
    }
    // Only the default branch is active: رام الله was switched off.
    open('/journal-entries', [{ element: <AppShell />, children: [{ path: '/journal-entries', element: <Defaults /> }] }]);
    expect(await screen.findByRole('combobox', { name: 'الفرع' })).toHaveTextContent('كل الفروع');
    expect(screen.getByTestId('filter')).toHaveTextContent('{}');
  });

  it('the platform owner reads no branches and has no switch', async () => {
    as('platform_owner');
    const calls: string[] = [];
    server.events.on('request:start', ({ request }) => calls.push(new URL(request.url).pathname));
    open('/platform');
    await sidebar();
    expect(screen.queryByRole('combobox')).not.toBeInTheDocument();
    expect(calls).not.toContain('/api/v1/branches');
    server.events.removeAllListeners();
  });

  it('the platform owner gets the platform navigation only', async () => {
    as('platform_owner');
    const router = open('/');

    const nav = await sidebar();
    await waitFor(() => expect(router.state.location.pathname).toBe('/platform'));
    expect(within(nav).getAllByRole('link').map((link) => link.textContent)).toEqual(['نظرة عامة', 'الشركات', 'الباقات']);
    expect(screen.queryByRole('combobox')).not.toBeInTheDocument();

    // Never a company's page (SB-01).
    act(() => void router.navigate('/sales-invoices'));
    expect(await screen.findByRole('heading', { name: 'لا تملك صلاحية لفتح هذه الصفحة' })).toBeInTheDocument();
  });

  it('a 401 sends to /login with the return path', async () => {
    const go = vi.spyOn(fullPage, 'go').mockImplementation(() => {});
    server.use(http.get('*/api/v1/me', () => HttpResponse.json({ message: '' }, { status: 401 })));
    window.history.replaceState(null, '', '/journal-entries?page=2');
    open('/journal-entries');

    await waitFor(() => expect(go).toHaveBeenCalledWith('/login?return=%2Fjournal-entries%3Fpage%3D2'));
    window.history.replaceState(null, '', '/');
  });

  it('shows the skeleton while /me loads', async () => {
    let answer: () => void = () => {};
    server.use(
      http.get('*/api/v1/me', async () => {
        await new Promise<void>((resolve) => (answer = resolve));
        return HttpResponse.json(meAnswers.owner);
      }),
    );
    open('/dashboard');
    expect(await screen.findByTestId('sidebar-skeleton')).toBeInTheDocument();
    expect(screen.getByTestId('top-bar-skeleton')).toBeInTheDocument();
    act(() => answer());
    expect(await sidebar()).toBeInTheDocument();
  });

  it('the skip link, the sidebar keys and the drawer work by keyboard', async () => {
    as('owner');
    open('/dashboard');
    const nav = await sidebar();

    // The skip link is the first Tab stop and leads to the content.
    const focusable = document.querySelectorAll('a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"])');
    const skip = screen.getByRole('link', { name: 'انتقل إلى المحتوى' });
    expect(focusable[0]).toBe(skip);
    expect(skip).toHaveAttribute('href', '#content');
    expect(document.getElementById('content')).toBeInTheDocument();

    // Up and Down move between the items and section headings.
    const dashboard = within(nav).getByRole('link', { name: 'لوحة التحكم' });
    dashboard.focus();
    fireEvent.keyDown(dashboard, { key: 'ArrowDown' });
    const sales = within(nav).getByRole('button', { name: 'المبيعات' });
    expect(sales).toHaveFocus();
    fireEvent.keyDown(sales, { key: 'ArrowDown' });
    const invoices = within(nav).getByRole('link', { name: 'فواتير المبيعات' });
    expect(invoices).toHaveFocus();
    fireEvent.keyDown(invoices, { key: 'ArrowUp' });
    expect(sales).toHaveFocus();
    // Left on an item of an open section leaves the focus where it is.
    invoices.focus();
    fireEvent.keyDown(invoices, { key: 'ArrowLeft' });
    expect(invoices).toHaveFocus();

    // Right closes a section (from an item it closes the item's section), Left opens it: mirrored for RTL.
    fireEvent.keyDown(invoices, { key: 'ArrowRight' });
    expect(sales).toHaveAttribute('aria-expanded', 'false');
    expect(sales).toHaveFocus();
    expect(within(nav).queryByRole('link', { name: 'فواتير المبيعات' })).not.toBeInTheDocument();
    fireEvent.keyDown(sales, { key: 'ArrowDown' });
    expect(within(nav).getByRole('button', { name: 'المشتريات' })).toHaveFocus();
    fireEvent.keyDown(sales, { key: 'ArrowLeft' });
    expect(sales).toHaveAttribute('aria-expanded', 'true');
    expect(within(nav).getByRole('link', { name: 'فواتير المبيعات' })).toBeInTheDocument();

    // The drawer opens from the toggle with the navigation inside, and Escape closes it.
    const toggle = screen.getByRole('button', { name: 'فتح القائمة' });
    toggle.focus();
    fireEvent.click(toggle);
    const drawer = await screen.findByRole('dialog', { name: 'القائمة الرئيسية' });
    expect(within(drawer).getByRole('link', { name: 'لوحة التحكم' })).toBeInTheDocument();
    fireEvent.keyDown(drawer, { key: 'Escape' });
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    expect(toggle).toHaveFocus();
  });

  it('a link of the drawer closes it, on the same path and on the current page too', async () => {
    as('owner');
    const router = open('/returns?type=sales_return');
    await sidebar();
    for (const [name, type] of [['مرتجعات المشتريات', 'purchase_return'], ['مرتجعات المشتريات', 'purchase_return']] as const) {
      fireEvent.click(screen.getByRole('button', { name: 'فتح القائمة' }));
      fireEvent.click(within(await screen.findByRole('dialog', { name: 'القائمة الرئيسية' })).getByRole('link', { name }));
      await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
      expect(router.state.location.search).toBe(`?type=${type}`);
    }
  });

  it('a changed form left from the drawer and kept takes the focus back to the page', async () => {
    as('owner');
    const router = open('/partners/new?kind=supplier');
    fireEvent.change(await screen.findByRole('textbox', { name: 'الاسم' }), { target: { value: 'مطبعة الأمل' } });
    const toggle = screen.getByRole('button', { name: 'فتح القائمة' });
    toggle.focus();
    fireEvent.click(toggle);
    const link = within(await screen.findByRole('dialog', { name: 'القائمة الرئيسية' })).getByRole('link', { name: 'العملاء' });
    link.focus();
    fireEvent.click(link);
    const ask = await screen.findByRole('alertdialog');
    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'القائمة الرئيسية' })).not.toBeInTheDocument());
    fireEvent.click(within(ask).getByRole('button', { name: 'إلغاء' }));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
    // The link that asked went with the drawer.
    expect(screen.getByRole('heading', { level: 1 })).toHaveFocus();
    expect(router.state.location.pathname).toBe('/partners/new');
  });

  it('the section of the current page stays open', async () => {
    as('owner');
    open('/vouchers');
    const nav = await sidebar();
    const cash = within(nav).getByRole('button', { name: 'النقد والشيكات' });
    fireEvent.keyDown(within(nav).getByRole('link', { name: 'السندات' }), { key: 'ArrowRight' });
    expect(cash).toHaveAttribute('aria-expanded', 'true');
    expect(within(nav).getByRole('link', { name: 'السندات' })).toHaveAttribute('aria-current', 'page');
  });

  it('/ keeps its query on the way home, and a screen on a shared path keeps its title', async () => {
    as('owner');
    const router = open('/?verified=1');
    await waitFor(() => expect(router.state.location.pathname + router.state.location.search).toBe('/dashboard?verified=1'));
    act(() => void router.navigate('/returns'));
    expect(await screen.findByRole('heading', { level: 1, name: 'مرتجعات المبيعات' })).toBeInTheDocument();
  });

  it('a failed sign-out says the session is still open', async () => {
    as('owner');
    const go = vi.spyOn(fullPage, 'go').mockImplementation(() => {});
    server.use(http.post('*/api/v1/logout', () => HttpResponse.json({ message: '' }, { status: 500 })));
    open('/dashboard');
    fireEvent.keyDown(await screen.findByRole('button', { name: /سامر خليل/ }), { key: 'Enter' });
    fireEvent.click(await screen.findByRole('menuitem', { name: 'تسجيل الخروج' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('تعذّر تسجيل الخروج');
    expect(go).not.toHaveBeenCalled();
  });

  it('/ focuses the search field of the current page', async () => {
    as('owner');
    open('/journal-entries', [
      {
        element: <AppShell />,
        children: [{ path: '/journal-entries', element: <input aria-label='بحث' data-page-search /> }],
      },
    ]);
    await sidebar();
    fireEvent.keyDown(document.body, { key: '/' });
    expect(screen.getByRole('textbox', { name: 'بحث' })).toHaveFocus();
  });
});

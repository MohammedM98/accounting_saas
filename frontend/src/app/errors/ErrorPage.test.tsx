import { useMutation, useQuery } from '@tanstack/react-query';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { useState } from 'react';
import { createMemoryRouter, RouterProvider, type RouteObject } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { api, ApiError, navigation as fullPage } from '@/lib/api';
import type { Me } from '@/lib/permissions';
import { meAnswers, type MeAnswer } from '@/test/mocks/me';
import { server } from '@/test/setup';
import { ErrorPage, SaveError } from './ErrorPage';

afterEach(() => {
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

// The app's own routes with one more page inside the shell, under the shell's error boundary.
function withPage(path: string, element: React.ReactNode): RouteObject[] {
  const routes = createRoutes();
  const find = (list: RouteObject[]): RouteObject | undefined =>
    list.map((route) => (route.id === 'pages' ? route : find(route.children ?? []))).find(Boolean);
  const pages = find(routes);
  if (!pages?.children) throw new Error('no pages route');
  pages.children.unshift({ path, element });
  return routes;
}

const sidebar = () => screen.queryByRole('navigation', { name: 'القائمة الرئيسية' });

// A list page as the screens will write it: the page is replaced by S1-14 when its load fails.
function InvoicesList() {
  const list = useQuery({
    queryKey: ['sales-invoices'],
    queryFn: () => api.get<{ data: { number: string }[] }>('/api/v1/sales-invoices'),
    retry: false,
  });
  if (list.error) return <ErrorPage error={list.error} onRetry={() => void list.refetch()} retrying={list.isFetching} />;
  if (!list.data) return null;
  return (
    <ul>
      {list.data.data.map((row) => (
        <li key={row.number}>{row.number}</li>
      ))}
    </ul>
  );
}

// A journal entry draft as the document form will hold it: a failed save keeps the form.
function JournalDraft() {
  const [memo, setMemo] = useState('');
  const save = useMutation({ mutationFn: () => api.post('/api/v1/journal-entries', { memo }) });
  return (
    <form
      onSubmit={(event) => {
        event.preventDefault();
        save.mutate();
      }}
    >
      {save.error && <SaveError error={save.error} />}
      <label>
        البيان
        <input value={memo} onChange={(event) => setMemo(event.target.value)} />
      </label>
      <button type='submit' disabled={save.isPending}>
        حفظ
      </button>
    </form>
  );
}

describe('the error pages', () => {
  it('an unknown route /xyz shows the 404 variant with "الصفحة الرئيسية"', async () => {
    as('accountant');
    open('/xyz');

    expect(await screen.findByRole('heading', { level: 1, name: 'الصفحة غير موجودة' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'الصفحة الرئيسية' })).toHaveAttribute('href', '/dashboard');
    expect(screen.getByRole('button', { name: 'العودة' })).toBeInTheDocument();
    // Inside the shell.
    expect(sidebar()).toBeInTheDocument();
  });

  it('a journal entry draft whose save fails with a 500 keeps every value and shows the message at its top', async () => {
    as('accountant');
    let fail = true;
    server.use(
      http.post('*/api/v1/journal-entries', () =>
        fail ? HttpResponse.json({ message: 'حدث خطأ غير متوقع' }, { status: 500 }) : HttpResponse.json({ data: { id: 1 } }, { status: 201 }),
      ),
    );
    open('/test/draft', withPage('/test/draft', <JournalDraft />));

    const memo = await screen.findByRole('textbox', { name: 'البيان' });
    fireEvent.change(memo, { target: { value: 'قيد افتتاحي' } });
    fireEvent.click(screen.getByRole('button', { name: 'حفظ' }));

    const message = await screen.findByRole('alert');
    expect(message).toHaveTextContent('لم يُحفظ: حدث خطأ غير متوقع');
    // The form is still there, with what was typed, the message above its fields, and not the 500 page.
    expect(screen.getByRole('textbox', { name: 'البيان' })).toHaveValue('قيد افتتاحي');
    expect(message.compareDocumentPosition(screen.getByRole('textbox', { name: 'البيان' })) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(screen.queryByRole('heading', { name: 'حدث خطأ غير متوقع' })).not.toBeInTheDocument();
    // "حفظ" works again.
    fail = false;
    await waitFor(() => expect(screen.getByRole('button', { name: 'حفظ' })).toBeEnabled());
    fireEvent.click(screen.getByRole('button', { name: 'حفظ' }));
    await waitFor(() => expect(screen.queryByRole('alert')).not.toBeInTheDocument());
  });

  it('a save that cannot reach the server says so at the top of the form', async () => {
    as('accountant');
    server.use(http.post('*/api/v1/journal-entries', () => HttpResponse.error()));
    open('/test/draft', withPage('/test/draft', <JournalDraft />));

    fireEvent.click(await screen.findByRole('button', { name: 'حفظ' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('لم يُحفظ: لا يوجد اتصال بالإنترنت');
  });

  it('when the connection drops, a list page shows the offline variant and retry loads it once back', async () => {
    as('data_entry');
    let online = false;
    server.use(
      http.get('*/api/v1/sales-invoices', () =>
        online ? HttpResponse.json({ data: [{ number: 'INV-0001' }] }) : HttpResponse.error(),
      ),
    );
    open('/test/invoices', withPage('/test/invoices', <InvoicesList />));

    expect(await screen.findByRole('heading', { level: 1, name: 'لا يوجد اتصال بالإنترنت' })).toBeInTheDocument();
    // Offline has only the retry, and no code line.
    expect(screen.queryByRole('link', { name: 'الصفحة الرئيسية' })).not.toBeInTheDocument();
    expect(screen.queryByText(/رمز الخطأ/)).not.toBeInTheDocument();
    online = true;
    fireEvent.click(screen.getByRole('button', { name: 'إعادة المحاولة' }));
    expect(await screen.findByText('INV-0001')).toBeInTheDocument();
  });

  it('a 500 while a page loads shows the generic message with retry and no code line', async () => {
    as('data_entry');
    server.use(http.get('*/api/v1/sales-invoices', () => HttpResponse.json({ message: 'حدث خطأ غير متوقع' }, { status: 500 })));
    open('/test/invoices', withPage('/test/invoices', <InvoicesList />));

    expect(await screen.findByRole('heading', { level: 1, name: 'حدث خطأ غير متوقع' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'إعادة المحاولة' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'الصفحة الرئيسية' })).toHaveAttribute('href', '/sales-invoices');
    expect(screen.queryByText(/رمز الخطأ/)).not.toBeInTheDocument();
  });

  it('a 404 while a page loads shows its code for support', async () => {
    as('data_entry');
    server.use(http.get('*/api/v1/sales-invoices', () => HttpResponse.json({ code: 'not_found', message: 'غير موجود' }, { status: 404 })));
    open('/test/invoices', withPage('/test/invoices', <InvoicesList />));

    expect(await screen.findByRole('heading', { level: 1, name: 'الصفحة غير موجودة' })).toBeInTheDocument();
    expect(screen.getByText('not_found')).toHaveAttribute('dir', 'ltr');
  });

  it('an expired subscription shows the subscription variant on /sales-invoices/new, with "تجديد الاشتراك" for the owner only', async () => {
    const expired = (me: Me): Me => ({ ...me, read_only: true, subscription: meAnswers.read_only.data.subscription });
    as('data_entry', expired);
    open('/sales-invoices/new');

    expect(await screen.findByRole('heading', { level: 1, name: 'انتهى الاشتراك: الشركة للقراءة فقط' })).toBeInTheDocument();
    expect(screen.getByText('انتهى في 15/11/2026')).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'تجديد الاشتراك' })).not.toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'متابعة القراءة' })).toHaveAttribute('href', '/sales-invoices');
  });

  it('the owner of an expired company sees "تجديد الاشتراك" on the subscription variant', async () => {
    as('read_only');
    open('/sales-invoices/new');

    const heading = await screen.findByRole('heading', { level: 1, name: 'انتهى الاشتراك: الشركة للقراءة فقط' });
    const block = heading.closest('section');
    if (!block) throw new Error('no block');
    // Main button first: the renewal, then the way on to reading.
    const links = within(block).getAllByRole('link');
    expect(links.map((link) => link.textContent)).toEqual(['تجديد الاشتراك', 'متابعة القراءة']);
    expect(links[0]).toHaveAttribute('href', '/subscription');
  });

  it('a viewer opening /users gets the 403 variant', async () => {
    as('viewer');
    open('/users');

    expect(await screen.findByRole('heading', { level: 1, name: 'لا تملك صلاحية لفتح هذه الصفحة' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'العودة' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'الصفحة الرئيسية' })).toHaveAttribute('href', '/dashboard');
  });

  it('focus moves to the heading', async () => {
    as('viewer');
    open('/users');

    const heading = await screen.findByRole('heading', { level: 1, name: 'لا تملك صلاحية لفتح هذه الصفحة' });
    await waitFor(() => expect(heading).toHaveFocus());
  });

  it('a page that throws while it renders shows the variant inside the shell', async () => {
    as('accountant');
    vi.spyOn(console, 'error').mockImplementation(() => {});
    function Broken(): never {
      throw new ApiError(403, 'forbidden', 'لا تملك صلاحية لهذا الإجراء');
    }
    open('/test/broken', withPage('/test/broken', <Broken />));

    expect(await screen.findByRole('heading', { level: 1, name: 'لا تملك صلاحية لفتح هذه الصفحة' })).toBeInTheDocument();
    expect(screen.getByText('forbidden')).toBeInTheDocument();
    expect(sidebar()).toBeInTheDocument();
  });

  it('a page whose code fails to load shows the 500 variant, and retry loads the page again', async () => {
    as('accountant');
    vi.spyOn(console, 'error').mockImplementation(() => {});
    const go = vi.spyOn(fullPage, 'go').mockImplementation(() => {});
    function Broken(): never {
      throw new TypeError('Failed to fetch dynamically imported module');
    }
    open('/test/broken?tab=2', withPage('/test/broken', <Broken />));

    expect(await screen.findByRole('heading', { level: 1, name: 'حدث خطأ غير متوقع' })).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'إعادة المحاولة' }));
    expect(go).toHaveBeenCalledWith('/test/broken?tab=2');
  });

  it('when the shell itself cannot load, the variant shows on a plain page without the sidebar', async () => {
    let fail = true;
    server.use(
      http.get('*/api/v1/me', () =>
        fail ? HttpResponse.json({ message: 'حدث خطأ غير متوقع' }, { status: 500 }) : HttpResponse.json(meAnswers.viewer),
      ),
    );
    open('/dashboard');

    expect(await screen.findByRole('heading', { level: 1, name: 'حدث خطأ غير متوقع' }, { timeout: 8000 })).toBeInTheDocument();
    expect(sidebar()).not.toBeInTheDocument();
    fail = false;
    fireEvent.click(screen.getByRole('button', { name: 'إعادة المحاولة' }));
    expect(await screen.findByRole('navigation', { name: 'القائمة الرئيسية' })).toBeInTheDocument();
  }, 15000);

  it('a blocked company shows its message and "تسجيل الخروج" on a plain page', async () => {
    server.use(
      http.get('*/api/v1/me', () => HttpResponse.json({ code: 'company_blocked', message: 'حساب الشركة موقوف، تواصل مع الدعم' }, { status: 403 })),
      http.post('*/api/v1/logout', () => new HttpResponse(null, { status: 204 })),
    );
    const go = vi.spyOn(fullPage, 'go').mockImplementation(() => {});
    open('/dashboard');

    expect(await screen.findByRole('heading', { level: 1, name: 'حساب الشركة موقوف، تواصل مع الدعم' })).toBeInTheDocument();
    expect(screen.getByText('لا تُفتح بيانات الشركة حتى يُرفع الإيقاف')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'العودة' })).not.toBeInTheDocument();
    expect(sidebar()).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'تسجيل الخروج' }));
    await waitFor(() => expect(go).toHaveBeenCalledWith('/login'));
  });
  it('on a plain page every variant offers the retry and no link back into the failed shell', async () => {
    server.use(http.get('*/api/v1/me', () => HttpResponse.json({ code: 'not_found', message: 'غير موجود' }, { status: 404 })));
    open('/dashboard');

    expect(await screen.findByRole('heading', { level: 1, name: 'الصفحة غير موجودة' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'إعادة المحاولة' })).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'الصفحة الرئيسية' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'العودة' })).not.toBeInTheDocument();
  });

  it('a failed sign-out of a blocked company says the session is still open', async () => {
    server.use(
      http.get('*/api/v1/me', () => HttpResponse.json({ code: 'company_blocked', message: 'حساب الشركة موقوف، تواصل مع الدعم' }, { status: 403 })),
      http.post('*/api/v1/logout', () => HttpResponse.json({ message: 'حدث خطأ غير متوقع' }, { status: 500 })),
    );
    open('/dashboard');

    fireEvent.click(await screen.findByRole('button', { name: 'تسجيل الخروج' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('تعذّر تسجيل الخروج');
  });

  it('a trial that ended shows its end date', async () => {
    as('data_entry', (me) => ({
      ...me,
      read_only: true,
      subscription: { status: 'expired', trial_ends_at: '2026-10-15T00:00:00.000000Z', current_period_ends_at: null, ends_on: '2026-10-15', suspended_on: null, trial_days_left: 0 },
    }));
    open('/sales-invoices/new');

    expect(await screen.findByText('انتهى في 15/10/2026')).toBeInTheDocument();
  });

  it('a suspended subscription shows the day of the suspension, not its paid end', async () => {
    as('data_entry', (me) => ({
      ...me,
      read_only: true,
      subscription: { status: 'suspended', trial_ends_at: null, current_period_ends_at: '2027-11-30T22:00:00Z', ends_on: '2027-11-30', suspended_on: '2026-12-05', trial_days_left: null },
    }));
    open('/sales-invoices/new');

    expect(await screen.findByText('انتهى في 05/12/2026')).toBeInTheDocument();
    expect(screen.queryByText('انتهى في 30/11/2027')).not.toBeInTheDocument();
  });
});

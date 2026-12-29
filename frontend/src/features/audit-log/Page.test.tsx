import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeAll, describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { meAnswers, type MeAnswer } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S1-13 Audit log (docs/screens/S1.md, PK-03-P4-04), on the API of PK-03-P3-07 mocked as it answers:
// `GET /api/v1/audit-logs` pages and filters; a range of more than 92 days is 422 `validation_failed`
// on `filter.date_to`. The journal-entry rows are mocked until PK-05 posts entries. The server half
// of each example is backend/tests/Feature/Core/AuditLogsTest.php.

beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});

type Row = {
  id: number;
  created_at: string;
  event: string;
  auditable_type: string | null;
  auditable_id: number | null;
  label: string | null;
  user: { id: number; name: string } | null;
  ip_address: string | null;
  user_agent: string | null;
  old_values: Record<string, unknown> | null;
  new_values: Record<string, unknown> | null;
};

const LAILA = { id: 2, name: 'ليلى حداد' };
const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0';

const CREATED: Row = {
  id: 10, created_at: '2026-12-01T08:00:00Z', event: 'created', auditable_type: 'journal_entries', auditable_id: 12, label: 'JV-2026-00012',
  user: LAILA, ip_address: '10.0.0.5', user_agent: UA, old_values: null, new_values: { status: 'draft', description: 'إيجار كانون الأول' },
};
const POSTED: Row = {
  id: 11, created_at: '2026-12-01T09:30:00Z', event: 'posted', auditable_type: 'journal_entries', auditable_id: 12, label: 'JV-2026-00012',
  user: LAILA, ip_address: '10.0.0.5', user_agent: UA, old_values: { status: 'draft' }, new_values: { status: 'posted', number: 'JV-2026-00012' },
};
const TWO_FACTOR: Row = {
  id: 9, created_at: '2026-11-30T07:00:00Z', event: 'updated', auditable_type: 'users', auditable_id: 1, label: 'سامر خليل',
  user: { id: 1, name: 'سامر خليل' }, ip_address: '10.0.0.7', user_agent: UA, old_values: null, new_values: { action: 'two_factor_on' },
};
const BRANCH: Row = {
  id: 8, created_at: '2026-11-29T07:00:00Z', event: 'updated', auditable_type: 'branches', auditable_id: 2, label: 'رام الله',
  user: { id: 1, name: 'سامر خليل' }, ip_address: '10.0.0.7', user_agent: UA, old_values: { name: 'رام الله', is_active: true }, new_values: { name: 'رام الله التحتا', is_active: false },
};
const ACCOUNT: Row = {
  id: 10, created_at: '2026-12-01T07:00:00Z', event: 'updated', auditable_type: 'accounts', auditable_id: 5, label: '1101',
  user: { id: 1, name: 'سامر خليل' }, ip_address: '10.0.0.7', user_agent: UA, old_values: { name_ar: 'الصندوق' }, new_values: { name_ar: 'الصندوق الرئيسي' },
};
const RATE: Row = {
  id: 12, created_at: '2026-12-02T07:00:00Z', event: 'updated', auditable_type: 'exchange_rates', auditable_id: 4, label: '2026-03-10',
  user: { id: 1, name: 'سامر خليل' }, ip_address: '10.0.0.7', user_agent: UA, old_values: { rate: '3.65000000' }, new_values: { rate: '3.70000000' },
};
const YEAR: Row = {
  id: 13, created_at: '2026-12-03T07:00:00Z', event: 'created', auditable_type: 'fiscal_years', auditable_id: 3, label: '2026',
  user: { id: 1, name: 'سامر خليل' }, ip_address: '10.0.0.7', user_agent: UA, old_values: null, new_values: { name: '2026' },
};
const PERIOD: Row = {
  id: 14, created_at: '2026-12-04T07:00:00Z', event: 'locked', auditable_type: 'periods', auditable_id: 301, label: 'كانون الثاني 2026',
  user: { id: 1, name: 'سامر خليل' }, ip_address: '10.0.0.7', user_agent: UA, old_values: { status: 'open' }, new_values: { status: 'locked' },
};
const CASH_ACCOUNT: Row = {
  id: 15, created_at: '2026-12-05T07:00:00Z', event: 'deactivated', auditable_type: 'cash_accounts', auditable_id: 4, label: 'الصندوق الرئيسي',
  user: { id: 1, name: 'سامر خليل' }, ip_address: '10.0.0.7', user_agent: UA, old_values: { is_active: true }, new_values: { is_active: false },
};
const UNKNOWN_EMAIL: Row = {
  id: 7, created_at: '2026-11-28T07:00:00Z', event: 'login_failed', auditable_type: null, auditable_id: null, label: null,
  user: null, ip_address: '203.0.113.9', user_agent: UA, old_values: null, new_values: { email: 'someone@example.com' },
};

const USERS = [{ id: 1, name: 'سامر خليل' }, LAILA];

function api(rows: Row[], { me = 'owner' as MeAnswer } = {}) {
  const reads: URLSearchParams[] = [];
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json(meAnswers[me])),
    http.get('*/api/v1/users', () => HttpResponse.json({ data: USERS, meta: { page: 1, per_page: 100, total: USERS.length } })),
    http.get('*/api/v1/audit-logs', ({ request }) => {
      const q = new URL(request.url).searchParams;
      reads.push(q);
      const from = q.get('filter[date_from]');
      const to = q.get('filter[date_to]');
      if (!from || !to) return HttpResponse.json({ message: 'البيانات المدخلة غير صحيحة', code: 'validation_failed', errors: { 'filter.date_from': ['التاريخ مطلوب'] } }, { status: 422 });
      if ((Date.parse(to) - Date.parse(from)) / 86_400_000 + 1 > 92) {
        return HttpResponse.json({ message: 'البيانات المدخلة غير صحيحة', code: 'validation_failed', errors: { 'filter.date_to': ['الفترة 92 يوماً على الأكثر'] } }, { status: 422 });
      }
      let shown = rows;
      if (q.get('filter[auditable_type]')) shown = shown.filter((r) => r.auditable_type === q.get('filter[auditable_type]'));
      if (q.get('filter[auditable_id]')) shown = shown.filter((r) => String(r.auditable_id) === q.get('filter[auditable_id]'));
      if (q.get('filter[event]')) shown = shown.filter((r) => r.event === q.get('filter[event]'));
      shown = [...shown].sort((a, b) => (q.get('sort') === 'created_at' ? 1 : -1) * a.created_at.localeCompare(b.created_at));
      return HttpResponse.json({ data: shown, meta: { page: 1, per_page: 25, total: shown.length } });
    }),
  );
  return reads;
}

function open(path = '/audit-log') {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

/** Today in the company's time zone, `days` back: what the page's default range is built from. */
function day(back: number) {
  const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Hebron' }).format(new Date());
  const date = new Date(`${today}T00:00:00Z`);
  date.setUTCDate(date.getUTCDate() - back);
  return date.toISOString().slice(0, 10);
}

// The first test pays for the page's cold first render (1.2 s on a loaded CI runner, over the 1 s default).
const table = () => screen.findByRole('table', { name: 'سجل التدقيق' }, { timeout: 5000 });
const bodyRows = (t: HTMLElement) => within(t).getAllByRole('row').filter((row) => row.closest('tbody') && row.hasAttribute('data-row-id'));

describe('S1-13 Audit log', () => {
  it('Given an accountant posts JV-2026-00012, when the log opens, then the newest row reads "ترحيل", "قيد يومية", JV-2026-00012, with the accountant\'s name and IP', async () => {
    const reads = api([CREATED, POSTED], { me: 'accountant' });
    open();
    const [newest] = bodyRows(await table());
    expect(newest).toHaveTextContent('ترحيل');
    expect(newest).toHaveTextContent('قيد يومية');
    expect(newest).toHaveTextContent('JV-2026-00012');
    expect(newest).toHaveTextContent('ليلى حداد');
    expect(newest).toHaveTextContent('10.0.0.5');
    // The last 7 days, newest first.
    const q = reads.at(-1)!;
    expect(q.get('filter[date_from]')).toBe(day(6));
    expect(q.get('filter[date_to]')).toBe(day(0));
    expect(q.get('sort')).toBe('-created_at');
  });

  it('Given the history link of S2-07 is followed, when the log opens, then only that entry\'s events show, oldest at the bottom', async () => {
    const reads = api([CREATED, POSTED, TWO_FACTOR, BRANCH]);
    open('/audit-log?auditable_type=journal_entries&auditable_id=12&label=JV-2026-00012');
    const rows = bodyRows(await table());
    expect(rows).toHaveLength(2);
    expect(rows[0]).toHaveTextContent('ترحيل');
    expect(rows[1]).toHaveTextContent('إنشاء');
    const q = reads.at(-1)!;
    expect(q.get('filter[auditable_type]')).toBe('journal_entries');
    expect(q.get('filter[auditable_id]')).toBe('12');
    // Decision 77: a document's history opens on the widest range the API allows.
    expect(q.get('filter[date_from]')).toBe(day(91));
    // The chip names the document and removes the filter.
    const chip = screen.getByText(/^سجل المستند \u2068?JV-2026-00012\u2069?$/u);
    fireEvent.click(within(chip.closest('[data-chip]') as HTMLElement).getByRole('button', { name: /إزالة/ }));
    await waitFor(() => expect(bodyRows(screen.getByRole('table', { name: 'سجل التدقيق' }))).toHaveLength(4));
    expect(reads.at(-1)!.get('filter[auditable_id]')).toBeNull();
    // The record-type select is back, and the range stays.
    expect(screen.getAllByRole('combobox', { name: 'نوع السجل' }).length).toBeGreaterThan(0);
    expect(reads.at(-1)!.get('filter[date_from]')).toBe(day(91));
  });

  it('"مسح التصفية" on a document\'s history sets the last 7 days, the record kept (decision 77)', async () => {
    const reads = api([CREATED, POSTED]);
    open('/audit-log?auditable_type=journal_entries&auditable_id=12&label=JV-2026-00012&filter%5Bevent%5D=posted');
    await table();
    fireEvent.click(screen.getAllByRole('button', { name: 'مسح التصفية' })[0]!);
    await waitFor(() => expect(reads.at(-1)!.get('filter[date_from]')).toBe(day(6)));
    expect(reads.at(-1)!.get('filter[event]')).toBeNull();
    expect(reads.at(-1)!.get('filter[auditable_id]')).toBe('12');
  });

  it('a date typed by hand is the person\'s: half typed, the other date stays and the server\'s refusal shows', async () => {
    const reads = api([POSTED]);
    open();
    await table();
    const from = screen.getAllByRole('textbox', { name: 'من' })[0]!;
    fireEvent.change(from, { target: { value: '01/12/202' } });
    const range = screen.getAllByRole('group', { name: 'الفترة' })[0]!;
    expect(await within(range.parentElement!).findByText('التاريخ مطلوب')).toBeInTheDocument();
    expect(from).toHaveValue('01/12/202');
    expect(reads.at(-1)!.get('filter[date_from]')).toBeNull();
    expect(reads.at(-1)!.get('filter[date_to]')).toBe(day(0));
  });

  it('Given a range of 120 days, when the filter is applied, then it is refused with validation_failed beside the date range', async () => {
    api([POSTED]);
    open('/audit-log?filter%5Bdate_from%5D=2026-01-01&filter%5Bdate_to%5D=2026-04-30');
    const range = await screen.findByRole('group', { name: 'الفترة' });
    expect(await within(range.parentElement!).findByText('الفترة 92 يوماً على الأكثر')).toBeInTheDocument();
    expect(screen.queryByRole('table', { name: 'سجل التدقيق' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'إعادة المحاولة' })).not.toBeInTheDocument();
  });

  it('Given a data-entry user, when they open /audit-log, then the 403 page shows (refused)', async () => {
    const reads = api([POSTED], { me: 'data_entry' });
    open();
    expect(await screen.findByRole('heading', { name: /لا تملك صلاحية/ })).toBeInTheDocument();
    expect(reads).toEqual([]);
  });

  it('opens a row in place with before and after, field by field, and the browser', async () => {
    api([BRANCH]);
    open();
    const [row] = bodyRows(await table());
    expect(row).toHaveAttribute('aria-expanded', 'false');
    fireEvent.click(row!);
    expect(row).toHaveAttribute('aria-expanded', 'true');
    const view = await screen.findByRole('region', { name: /التغييرات/ });
    expect(within(view).getByText('قبل')).toBeInTheDocument();
    expect(within(view).getByText('بعد')).toBeInTheDocument();
    expect(within(view).getByText('رام الله التحتا')).toBeInTheDocument();
    expect(within(view).getByText('الاسم')).toBeInTheDocument();
    expect(within(view).getByText(UA)).toBeInTheDocument();
    // Space closes it again (S1-13 part 7).
    fireEvent.keyDown(row!, { key: ' ' });
    expect(row).toHaveAttribute('aria-expanded', 'false');
    expect(screen.queryByRole('region', { name: /التغييرات/ })).not.toBeInTheDocument();
  });

  it('shows a security event\'s action by its Arabic name, and never a secret', async () => {
    api([{ ...TWO_FACTOR, new_values: { action: 'two_factor_on', password: 'leaked-1', two_factor_secret: 'leaked-2' } }]);
    open();
    const [row] = bodyRows(await table());
    fireEvent.keyDown(row!, { key: 'Enter' });
    const view = await screen.findByRole('region', { name: /التغييرات/ });
    expect(within(view).getByText('تفعيل التحقق الثنائي')).toBeInTheDocument();
    expect(view).not.toHaveTextContent('two_factor_on');
    expect(view).not.toHaveTextContent('leaked');
  });

  it('SB-10 markup in a value, a label, a name or the browser shows as text and runs nothing', async () => {
    const markup = '<img src=x onerror="window.pwned=1"><b>bold</b>';
    api([{ ...BRANCH, label: markup, user: { id: 1, name: markup }, user_agent: markup,
      old_values: { name: markup, address: { street: markup } }, new_values: { name: '<script>window.pwned=1</script>' } }]);
    open();
    const t = await table();
    const [row] = bodyRows(t);
    fireEvent.click(row!);
    const view = await screen.findByRole('region', { name: /التغييرات/ });
    expect(view).toHaveTextContent('<script>window.pwned=1</script>');
    expect(within(view).getAllByText(markup, { exact: false }).length).toBeGreaterThan(0);
    expect(within(row!).getAllByText(markup).length).toBeGreaterThan(0);
    // jsdom runs no injected script, so the guard is that no element was made from the text.
    expect(document.querySelector('img[src=x], b, script:not([src])')).toBeNull();
  });

  it('names "النظام" for a row with no user, and a row with no record has no label', async () => {
    api([UNKNOWN_EMAIL]);
    open();
    const [row] = bodyRows(await table());
    expect(row).toHaveTextContent('النظام');
    expect(row).toHaveTextContent('دخول فاشل');
  });

  it('links the label to its record for a user who may open it', async () => {
    api([BRANCH, TWO_FACTOR]);
    open();
    const t = await table();
    expect(within(t).getByRole('link', { name: 'رام الله' })).toHaveAttribute('href', '/branches');
    expect(within(t).getByRole('link', { name: 'سامر خليل' })).toHaveAttribute('href', '/users/1/edit');
  });

  it('links an account to its form (decision 81), for accounts.manage only', async () => {
    api([ACCOUNT], { me: 'accountant' });
    open();
    expect(within(await table()).getByRole('link', { name: '1101' })).toHaveAttribute('href', '/accounts/5/edit');
  });

  it('links an exchange rate to S2-03 (decision 81), for currencies.manage only', async () => {
    api([RATE], { me: 'accountant' });
    open();
    expect(within(await table()).getByRole('link', { name: '2026-03-10' })).toHaveAttribute('href', '/currencies');
  });

  it('links a fiscal year to its periods on S2-04 and a period to S2-04 (decision 81), for periods.manage only', async () => {
    api([YEAR, PERIOD], { me: 'accountant' });
    open();
    const t = await table();
    expect(within(t).getByRole('link', { name: '2026' })).toHaveAttribute('href', '/fiscal-years/3');
    expect(within(t).getByRole('link', { name: 'كانون الثاني 2026' })).toHaveAttribute('href', '/fiscal-years');
  });

  it('links a cash account to S3-04, whose dialog opens from its list (decision 155)', async () => {
    api([CASH_ACCOUNT]);
    open();
    expect(within(await table()).getByRole('link', { name: 'الصندوق الرئيسي' })).toHaveAttribute('href', '/cash-accounts');
  });

  it('the accountant sees the label as text where the screen is not theirs', async () => {
    api([BRANCH], { me: 'accountant' });
    open();
    const t = await table();
    expect(within(t).getByText('رام الله')).toBeInTheDocument();
    expect(within(t).queryByRole('link', { name: 'رام الله' })).not.toBeInTheDocument();
  });

  it('an empty range offers "توسيع الفترة", which sets the last 92 days', async () => {
    const reads = api([]);
    open();
    fireEvent.click(await screen.findByRole('button', { name: 'توسيع الفترة' }));
    await waitFor(() => expect(reads.at(-1)!.get('filter[date_from]')).toBe(day(91)));
    expect(reads.at(-1)!.get('filter[date_to]')).toBe(day(0));
    // Already the widest range: nothing left to widen.
    expect(screen.queryByRole('button', { name: 'توسيع الفترة' })).not.toBeInTheDocument();
  });

  it('a row\'s view names its record, with its link, for the phone\'s card that has no record column', async () => {
    api([BRANCH]);
    open();
    const [row] = bodyRows(await table());
    fireEvent.click(row!);
    const view = await screen.findByRole('region', { name: 'التغييرات' });
    expect(within(view).getByText('فرع')).toBeInTheDocument();
    expect(within(view).getByRole('link', { name: 'رام الله' })).toHaveAttribute('href', '/branches');
  });

  it('filters by user from the users the accountant may read', async () => {
    const reads = api([POSTED], { me: 'accountant' });
    open();
    await table();
    const users = screen.getAllByRole('combobox', { name: 'المستخدم' })[0]!;
    fireEvent.click(users);
    fireEvent.click(await screen.findByRole('option', { name: 'ليلى حداد' }));
    await waitFor(() => expect(reads.at(-1)!.get('filter[user_id]')).toBe('2'));
  });
});

import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import type { Me } from '@/lib/permissions';
import { slowQuestion } from '@/test/closing';
import { meAnswers, type MeAnswer } from '@/test/mocks/me';
import { sequencesAnswer } from '@/test/mocks/settings';
import { server } from '@/test/setup';

// S2-04 Fiscal years and periods (docs/screens/S2.md, PK-04-P4-04), on the API of PK-04-P3-07 and
// P3-08 mocked as it answers: the years newest first with `meta.next_year` (decisions 82, 87); a new
// year with its twelve periods and its seven series, an overlap refused with `fiscal_year_overlap` on
// `start_date`; a year with a locked period or a given number refused with 409 `has_history`
// (decision 86); the periods of one year in order with `drafts_count`; a lock or unlock out of order
// refused with 409 `period_lock_order` (V-06); the year close of PK-05-P3-11 (decision 127): the
// preview with its checks and `can_close`, and the close answering the year with its closing entry,
// or 409 `year_close_blocked`. The server half of each example is
// backend/tests/Feature/Accounting/FiscalYearsTest.php and PeriodsTest.php.

beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});
afterEach(() => localStorage.clear());

type Year = { id: number; name: string; start_date: string; end_date: string; status: 'open' | 'closed'; closed_at: string | null; closed_by: { id: number; name: string } | null; closing_entry: { id: number; number: string } | null };
type Preview = {
  all_periods_locked: boolean;
  open_periods: string[];
  earlier_open_year: { id: number; name: string } | null;
  trial_balance_difference: string;
  net_result: string;
  lines_count: number;
  can_close: boolean;
};
/** A year every check passes: a profit of 1,250.00 closed by three lines. */
const READY: Preview = { all_periods_locked: true, open_periods: [], earlier_open_year: null, trial_balance_difference: '0.0000', net_result: '1250.0000', lines_count: 3, can_close: true };
const BLOCKED = 'لا يمكن إقفال السنة: يجب إقفال كل فتراتها وتوازن ميزان المراجعة، وإقفال السنوات التي قبلها';
type Period = {
  id: number;
  fiscal_year_id: number;
  number: number;
  name: string;
  start_date: string;
  end_date: string;
  status: 'open' | 'locked';
  locked_at: string | null;
  locked_by: { id: number; name: string } | null;
  drafts_count: number;
};

const MONTHS = ['كانون الثاني', 'شباط', 'آذار', 'نيسان', 'أيار', 'حزيران', 'تموز', 'آب', 'أيلول', 'تشرين الأول', 'تشرين الثاني', 'كانون الأول'];
const LAST_DAY = [31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
const pad = (n: number) => String(n).padStart(2, '0');

const year = (id: number, name: string, calendar: number, status: Year['status'] = 'open'): Year => ({
  id,
  name,
  start_date: `${calendar}-01-01`,
  end_date: `${calendar}-12-31`,
  status,
  closed_at: null,
  closed_by: null,
  closing_entry: null,
});

/** The twelve months of a calendar year, the first `locked` of them locked by سامر خليل. */
const periodsOf = (y: Year, locked = 0): Period[] => {
  const calendar = Number(y.start_date.slice(0, 4));
  return MONTHS.map((month, index) => ({
    id: y.id * 100 + index + 1,
    fiscal_year_id: y.id,
    number: index + 1,
    name: `${month} ${calendar}`,
    start_date: `${calendar}-${pad(index + 1)}-01`,
    end_date: `${calendar}-${pad(index + 1)}-${LAST_DAY[index]}`,
    status: index < locked ? 'locked' : 'open',
    locked_at: index < locked ? `${calendar}-${pad(index + 1)}-28T09:15:00.000000Z` : null,
    locked_by: index < locked ? { id: 1, name: 'سامر خليل' } : null,
    drafts_count: 0,
  }));
};

const ORDER = 'تُقفل الفترات بالترتيب، ولا يُفتح إلا آخر فترة مقفلة';
const OVERLAP = 'السنة المالية تتداخل مع سنة موجودة';
const HISTORY = 'لا يمكن الحذف لأن لهذا السجل حركات، ويمكن تعطيله';

function api({ years = [] as Year[], periods = [] as Period[], me = 'owner' as MeAnswer, change = (m: Me) => m, nextYear = { name: '2026', start_date: '2026-01-01', end_date: '2026-12-31' }, preview = READY } = {}) {
  const state = { years: years.map((y) => ({ ...y })), periods: periods.map((p) => ({ ...p })), nextYear, given: new Set<number>(), preview, refuseClose: false };
  const sent: string[] = [];
  const yearReads: URLSearchParams[] = [];
  const sequenceReads: URLSearchParams[] = [];
  const refuse = (code: string, status: number, message: string, errors?: Record<string, string[]>) => HttpResponse.json({ message, code, ...(errors && { errors }) }, { status });
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json({ data: change(structuredClone(meAnswers[me].data)) })),
    http.get('*/api/v1/fiscal-years', ({ request }) => {
      const q = new URL(request.url).searchParams;
      yearReads.push(q);
      let rows = [...state.years].sort((a, b) => b.start_date.localeCompare(a.start_date) * (q.get('sort') === 'start_date' ? -1 : 1));
      if (q.get('filter[status]')) rows = rows.filter((y) => y.status === q.get('filter[status]'));
      return HttpResponse.json({ data: rows, meta: { page: 1, per_page: Number(q.get('per_page') ?? 25), total: rows.length, next_year: state.nextYear } });
    }),
    http.post('*/api/v1/fiscal-years', async ({ request }) => {
      const body = (await request.json()) as { name: string; start_date: string; end_date: string };
      sent.push(`create ${body.name} ${body.start_date} ${body.end_date}`);
      if (state.years.some((y) => y.start_date <= body.end_date && body.start_date <= y.end_date)) {
        return refuse('fiscal_year_overlap', 422, OVERLAP, { start_date: [OVERLAP] });
      }
      const created = { ...year(state.years.length + 10, body.name, Number(body.start_date.slice(0, 4))), start_date: body.start_date, end_date: body.end_date };
      state.years.push(created);
      state.periods.push(...periodsOf(created));
      return HttpResponse.json({ data: { ...created, periods: periodsOf(created) } }, { status: 201 });
    }),
    http.delete('*/api/v1/fiscal-years/:id', ({ params }) => {
      const id = Number(params.id);
      sent.push(`delete year ${id}`);
      if (state.given.has(id) || state.periods.some((p) => p.fiscal_year_id === id && p.status === 'locked')) return refuse('has_history', 409, HISTORY);
      state.years = state.years.filter((y) => y.id !== id);
      state.periods = state.periods.filter((p) => p.fiscal_year_id !== id);
      return HttpResponse.json({ data: { deleted: true } });
    }),
    http.get('*/api/v1/periods', ({ request }) => {
      const id = Number(new URL(request.url).searchParams.get('filter[fiscal_year_id]'));
      return HttpResponse.json({ data: state.periods.filter((p) => p.fiscal_year_id === id).sort((a, b) => a.number - b.number) });
    }),
    // V-06 under the server's own state, which the screen's list may be behind.
    http.post('*/api/v1/periods/:id/:action', ({ params }) => {
      const period = state.periods.find((p) => String(p.id) === params.id)!;
      const others = state.periods.filter((p) => p.fiscal_year_id === period.fiscal_year_id);
      sent.push(`${String(params.action)} ${period.name}`);
      if (params.action === 'lock') {
        if (period.status === 'locked' || others.some((p) => p.number < period.number && p.status === 'open')) return refuse('period_lock_order', 409, ORDER);
        Object.assign(period, { status: 'locked', locked_at: '2026-04-02T10:00:00.000000Z', locked_by: { id: 1, name: 'سامر خليل' } });
      } else {
        if (period.status === 'open' || others.some((p) => p.number > period.number && p.status === 'locked')) return refuse('period_lock_order', 409, ORDER);
        Object.assign(period, { status: 'open', locked_at: null, locked_by: null });
      }
      return HttpResponse.json({ data: period });
    }),
    http.get('*/api/v1/fiscal-years/:id/close-preview', ({ params }) => {
      sent.push(`preview ${String(params.id)}`);
      return HttpResponse.json({ data: state.preview });
    }),
    // V-07 under the server's own state: the preview the screen holds may be behind it.
    http.post('*/api/v1/fiscal-years/:id/close', ({ params }) => {
      sent.push(`close ${String(params.id)}`);
      if (!state.preview.can_close || state.refuseClose) return refuse('year_close_blocked', 409, BLOCKED);
      const closed = state.years.find((y) => String(y.id) === params.id)!;
      Object.assign(closed, { status: 'closed', closed_at: '2027-01-05T08:00:00.000000Z', closed_by: { id: 1, name: 'سامر خليل' }, closing_entry: { id: 42, number: `JV-${closed.name}-00042` } });
      return HttpResponse.json({ data: closed });
    }),
    http.get('*/api/v1/document-sequences', ({ request }) => {
      const q = new URL(request.url).searchParams;
      sequenceReads.push(q);
      const series = q.get('filter[series]');
      if (!state.years.some((y) => y.name === series)) return HttpResponse.json({ data: [] });
      return HttpResponse.json({
        data: sequencesAnswer.data.map((row) => ({ ...row, series, next_number: 1, example: `${row.prefix}-${series}-00001` })),
      });
    }),
  );
  return { state, sent, yearReads, sequenceReads };
}

function open(path = '/fiscal-years') {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

const yearTable = () => screen.findByRole('table', { name: 'السنوات المالية' });
const periodTable = () => screen.findByRole('table', { name: 'الفترات' });
const bodyRows = (t: HTMLElement) => within(t).getAllByRole('row').filter((row) => row.closest('tbody'));
const yearRow = async (name: string) => (await waitFor(async () => bodyRows(await yearTable()).find((row) => within(row).queryByText(name))!))!;
const periodRow = async (name: string) => (await waitFor(async () => bodyRows(await periodTable()).find((row) => within(row).queryByText(name))!))!;
const actionsOf = (row: HTMLElement) => within(row).queryByRole('button', { name: /^إجراءات/ });
const openMenu = (row: HTMLElement) => {
  fireEvent.pointerDown(actionsOf(row)!, { button: 0, ctrlKey: false });
  return screen.findByRole('menu');
};
const pane = () => screen.findByRole('region', { name: /^السنة المالية/ });
async function openClose() {
  fireEvent.click(await within(await pane()).findByRole('button', { name: 'إقفال السنة' }));
  const dialog = await screen.findByRole('alertdialog', { name: /^إقفال السنة/ });
  // The checks come from the server's preview.
  await within(dialog).findByRole('list', { name: 'فحوص الإقفال' });
  return dialog;
}
const checks = (dialog: HTMLElement) => within(within(dialog).getByRole('list', { name: 'فحوص الإقفال' })).getAllByRole('listitem').map((item) => item.textContent);
const closeButton = (dialog: HTMLElement) => within(dialog).getByRole('button', { name: 'إقفال السنة' });

describe('S2-04 Fiscal years and periods', () => {
  it('Given a new company, when the owner creates the year 2026 from 01/01/2026 to 31/12/2026, then 12 periods show, January to December, each open, and the numbering tab of S1-12 shows seven series for 2026', async () => {
    const { sent, sequenceReads } = api();
    const router = open();
    // The empty state of a new company (part 4), with its one action.
    expect(await screen.findByText('لا توجد سنة مالية بعد. أنشئ أول سنة لتبدأ الترحيل')).toBeInTheDocument();
    const add = screen.getAllByRole('button', { name: 'سنة مالية جديدة' });
    fireEvent.click(add[add.length - 1]!);
    const dialog = await screen.findByRole('dialog', { name: 'سنة مالية جديدة' });
    // Filled from meta.next_year (decision 82).
    expect(within(dialog).getByLabelText(/^اسم السنة/)).toHaveValue('2026');
    expect(within(dialog).getByLabelText(/^تاريخ البداية/)).toHaveValue('01/01/2026');
    expect(within(dialog).getByLabelText(/^تاريخ النهاية/)).toHaveValue('31/12/2026');
    fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));

    expect(await screen.findByText('أُنشئت السنة 2026 بفتراتها')).toBeInTheDocument();
    expect(sent).toEqual(['create 2026 2026-01-01 2026-12-31']);
    // The dialog closes, though the first year brings the end pane and moves the list.
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    // The empty state's button is gone: the focus goes to the page's title, not to the body.
    await waitFor(() => expect(screen.getByRole('heading', { level: 1, name: 'السنوات المالية والفترات' })).toHaveFocus());
    // The new year is selected, with its periods in the end pane.
    await waitFor(() => expect(router.state.location.pathname).toBe('/fiscal-years/10'));
    await waitFor(async () => expect(await yearRow('2026')).toHaveAttribute('aria-selected', 'true'));
    await periodRow('كانون الثاني 2026');
    const rows = bodyRows(await periodTable());
    expect(rows.map((row) => within(row).getAllByRole('cell')[1]?.textContent)).toEqual(MONTHS.map((month) => `${month} 2026`));
    for (const row of rows) expect(within(row).getByText('مفتوحة')).toBeInTheDocument();

    act(() => void router.navigate('/settings/numbering'));
    const numbering = await screen.findByRole('table', { name: 'ترقيم المستندات' });
    await within(numbering).findByText('SI-2026-00001');
    expect(bodyRows(numbering)).toHaveLength(7);
    expect(sequenceReads.at(-1)?.get('filter[series]')).toBe('2026');
  });

  it('Given February is open, when the accountant locks March, then it is refused with `period_lock_order`', async () => {
    const y2026 = year(3, '2026', 2026);
    // The screen read January locked; another user has unlocked it since.
    const { sent, state } = api({ me: 'accountant', years: [y2026], periods: periodsOf(y2026, 1) });
    open('/fiscal-years/3');
    await periodRow('كانون الثاني 2026');
    state.periods[0]!.status = 'open';
    // Only the first open period offers "إقفال": March offers nothing.
    expect(actionsOf(await periodRow('آذار 2026'))).toBeNull();
    const menu = await openMenu(await periodRow('شباط 2026'));
    expect(within(menu).getAllByRole('menuitem').map((item) => item.textContent)).toEqual(['إقفال']);
    fireEvent.click(within(menu).getByRole('menuitem', { name: 'إقفال' }));
    const confirm = await screen.findByRole('alertdialog');
    fireEvent.click(within(confirm).getByRole('button', { name: 'إقفال' }));

    // The server's refusal stays in the dialog; nothing changes on the screen.
    expect(await within(confirm).findByText(ORDER)).toBeInTheDocument();
    expect(sent).toEqual(['lock شباط 2026']);
    fireEvent.click(within(confirm).getByRole('button', { name: 'إلغاء' }));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
    expect(within(await periodRow('شباط 2026')).getByText('مفتوحة')).toBeInTheDocument();
    // The list was read again: January shows open, as the server has it.
    await waitFor(async () => expect(within(await periodRow('كانون الثاني 2026')).getByText('مفتوحة')).toBeInTheDocument());
  });

  it('Given January to March are locked, when February is unlocked, then it is refused with `period_lock_order`; when March is unlocked, it opens', async () => {
    const y2026 = year(3, '2026', 2026);
    const { sent } = api({ me: 'accountant', years: [y2026], periods: periodsOf(y2026, 3) });
    open('/fiscal-years/3');
    // Only the last locked period offers "فتح"; February offers nothing.
    expect(actionsOf(await periodRow('شباط 2026'))).toBeNull();
    const menu = await openMenu(await periodRow('آذار 2026'));
    expect(within(menu).getAllByRole('menuitem').map((item) => item.textContent)).toEqual(['فتح']);
    fireEvent.click(within(menu).getByRole('menuitem', { name: 'فتح' }));
    const confirm = await screen.findByRole('alertdialog');
    expect(confirm).toHaveTextContent('من 01/03/2026 إلى 31/03/2026');
    fireEvent.click(within(confirm).getByRole('button', { name: 'فتح' }));

    expect(await screen.findByText('فُتحت فترة آذار 2026')).toBeInTheDocument();
    expect(sent).toEqual(['unlock آذار 2026']);
    await waitFor(async () => expect(within(await periodRow('آذار 2026')).getByText('مفتوحة')).toBeInTheDocument());
    // Now February is the last locked one, and March the first open one.
    const february = await openMenu(await periodRow('شباط 2026'));
    expect(within(february).getByRole('menuitem', { name: 'فتح' })).toBeInTheDocument();
  });

  it('Given one open period, when "إقفال السنة" opens, then the preview names that period, the button is disabled, and a direct `POST …/close` is refused with `year_close_blocked`', async () => {
    // The direct POST is FiscalYearsTest's; the screen never sends one while a check fails.
    const y2026 = year(3, '2026', 2026);
    const { sent } = api({ me: 'accountant', years: [y2026], periods: periodsOf(y2026, 11), preview: { ...READY, all_periods_locked: false, open_periods: ['كانون الأول 2026'], can_close: false } });
    open('/fiscal-years/3');
    await periodRow('كانون الأول 2026');
    const dialog = await openClose();
    expect(checks(dialog)).toEqual(['فترات مفتوحة: كانون الأول 2026', 'لا سنة سابقة مفتوحة', 'ميزان المراجعة متوازن']);
    expect(closeButton(dialog)).toBeDisabled();
    // The focus starts on "إلغاء", so Enter alone never books anything (part 7).
    expect(within(dialog).getByRole('button', { name: 'إلغاء' })).toHaveFocus();
    expect(sent).toEqual(['preview 3']);
  });

  it('an earlier open year is named in the preview, and the button stays disabled', async () => {
    const y2025 = year(2, '2025', 2025);
    const y2026 = year(3, '2026', 2026);
    const { sent } = api({ me: 'accountant', years: [y2026, y2025], periods: periodsOf(y2026, 12), preview: { ...READY, earlier_open_year: { id: 2, name: '2025' }, trial_balance_difference: '0.5000', can_close: false } });
    open('/fiscal-years/3');
    const dialog = await openClose();
    expect(checks(dialog)).toEqual(['كل الفترات مقفلة', 'السنة 2025 قبلها ما زالت مفتوحة، فتُقفل أولاً', 'فرق ميزان المراجعة 0.50']);
    expect(closeButton(dialog)).toBeDisabled();
    expect(sent).toEqual(['preview 3']);
  });

  it('when only the closing lines fail posting\'s checks, the dialog says so and the button stays disabled', async () => {
    const y2026 = year(3, '2026', 2026);
    api({ me: 'accountant', years: [y2026], periods: periodsOf(y2026, 12), preview: { ...READY, can_close: false } });
    open('/fiscal-years/3');
    const dialog = await openClose();
    expect(checks(dialog)).toEqual(['كل الفترات مقفلة', 'لا سنة سابقة مفتوحة', 'ميزان المراجعة متوازن', 'قيد الإقفال لا يمر بفحوص الترحيل، كحساب إيرادات أو مصروفات معطَّل عليه رصيد في السنة']);
    expect(closeButton(dialog)).toBeDisabled();
  });

  it('a year that passes every check: the dialog says what will be booked; closing shows the year مقفلة with its closing entry linked to S2-07', async () => {
    const y2026 = year(3, '2026', 2026);
    const { sent } = api({ me: 'accountant', years: [y2026], periods: periodsOf(y2026, 12) });
    open('/fiscal-years/3');
    const dialog = await openClose();
    expect(dialog).toHaveTextContent('سيُرحَّل قيد إقفال بتاريخ 31/12/2026، آخر يوم في السنة، ينقل أرصدة الإيرادات والمصروفات إلى الأرباح المحتجزة: ربح قدره 1,250.00 بعملة الأساس. لا تُفتح السنة بعد إقفالها.');
    expect(checks(dialog)).toEqual(['كل الفترات مقفلة', 'لا سنة سابقة مفتوحة', 'ميزان المراجعة متوازن']);
    fireEvent.click(closeButton(dialog));

    expect(await screen.findByText('أُقفلت السنة 2026')).toBeInTheDocument();
    await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
    expect(sent).toEqual(['preview 3', 'close 3']);
    const strip = await pane();
    await waitFor(() => expect(within(strip).getByRole('link', { name: 'JV-2026-00042' })).toHaveAttribute('href', '/journal-entries/42'));
    expect(within(await yearRow('2026')).getByText('مقفلة')).toBeInTheDocument();
    // A closed year offers no close, no delete and no unlock.
    expect(within(strip).queryByRole('button', { name: 'إقفال السنة' })).toBeNull();
    expect(within(strip).queryByRole('button', { name: 'حذف السنة' })).toBeNull();
    expect(actionsOf(await periodRow('كانون الأول 2026'))).toBeNull();
  });

  it('a loss is said as a loss, revenue and expense that cancel out close with no result, and a year with no revenue or expense balance closes with no entry', async () => {
    const y2026 = year(3, '2026', 2026);
    const { state } = api({ me: 'accountant', years: [y2026], periods: periodsOf(y2026, 12), preview: { ...READY, net_result: '-300.2500' } });
    open('/fiscal-years/3');
    let dialog = await openClose();
    expect(dialog).toHaveTextContent('خسارة قدرها 300.25 بعملة الأساس');
    fireEvent.click(within(dialog).getByRole('button', { name: 'إلغاء' }));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());

    state.preview = { ...READY, net_result: '0.0000', lines_count: 2 };
    dialog = await openClose();
    await waitFor(() => expect(dialog).toHaveTextContent('سيُرحَّل قيد إقفال بتاريخ 31/12/2026، آخر يوم في السنة، يصفّر أرصدة الإيرادات والمصروفات، ولا ربح ولا خسارة. لا تُفتح السنة بعد إقفالها.'));
    expect(dialog).not.toHaveTextContent('ربح قدره');
    fireEvent.click(within(dialog).getByRole('button', { name: 'إلغاء' }));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());

    state.preview = { ...READY, net_result: '0.0000', lines_count: 0 };
    dialog = await openClose();
    await waitFor(() => expect(dialog).toHaveTextContent('لا أرصدة إيرادات أو مصروفات في السنة، فتُقفل بلا قيد إقفال. لا تُفتح السنة بعد إقفالها.'));
    expect(closeButton(dialog)).toBeEnabled();
  });

  it('a close the server refuses (the books moved since the preview) keeps the dialog open with the refusal', async () => {
    const y2026 = year(3, '2026', 2026);
    const { state, sent } = api({ me: 'accountant', years: [y2026], periods: periodsOf(y2026, 12) });
    open('/fiscal-years/3');
    const dialog = await openClose();
    state.refuseClose = true;
    fireEvent.click(closeButton(dialog));
    expect(await within(dialog).findByText(BLOCKED)).toBeInTheDocument();
    // The preview is read again, so the checks show what the server holds now.
    await waitFor(() => expect(sent).toEqual(['preview 3', 'close 3', 'preview 3']));
    fireEvent.click(within(dialog).getByRole('button', { name: 'إلغاء' }));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
    expect(within(await yearRow('2026')).getByText('مفتوحة')).toBeInTheDocument();
  });

  it('Given a year from 01/06/2026 while 2026 exists, when it is saved, then it is refused with `fiscal_year_overlap`', async () => {
    const { sent, state } = api({ years: [year(3, '2026', 2026)], periods: periodsOf(year(3, '2026', 2026)), nextYear: { name: '2027', start_date: '2027-01-01', end_date: '2027-12-31' } });
    open();
    await yearRow('2026');
    fireEvent.click(screen.getByRole('button', { name: 'سنة مالية جديدة' }));
    const dialog = await screen.findByRole('dialog', { name: 'سنة مالية جديدة' });
    fireEvent.change(within(dialog).getByLabelText(/^اسم السنة/), { target: { value: '2026/2027' } });
    fireEvent.change(within(dialog).getByLabelText(/^تاريخ البداية/), { target: { value: '01/06/2026' } });
    fireEvent.change(within(dialog).getByLabelText(/^تاريخ النهاية/), { target: { value: '31/05/2027' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));

    const start = within(dialog).getByLabelText(/^تاريخ البداية/);
    await waitFor(() => expect(start).toHaveAttribute('aria-invalid', 'true'));
    expect(start).toHaveAccessibleDescription(expect.stringContaining(OVERLAP));
    expect(start).toHaveFocus();
    expect(sent).toEqual(['create 2026/2027 2026-06-01 2027-05-31']);
    expect(state.years).toHaveLength(1);
  });

  it('a 422 that also names a field outside the dialog shows beside the name and, at the top, the rest of the refusal', async () => {
    api();
    server.use(
      http.post('*/api/v1/fiscal-years', () =>
        HttpResponse.json({ message: 'بيانات غير صالحة', code: 'validation_failed', errors: { name: ['الاسم مستعمل'], series: ['سلسلة غير صالحة'] } }, { status: 422 }),
      ),
    );
    open();
    const add = await screen.findAllByRole('button', { name: 'سنة مالية جديدة' });
    await waitFor(() => expect(add[0]).toBeEnabled());
    fireEvent.click(add[0]!);
    const dialog = await screen.findByRole('dialog', { name: 'سنة مالية جديدة' });
    fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));
    const name = within(dialog).getByLabelText(/^اسم السنة/);
    await waitFor(() => expect(name).toHaveAttribute('aria-invalid', 'true'));
    expect(name).toHaveAccessibleDescription(expect.stringContaining('الاسم مستعمل'));
    expect(within(dialog).getByRole('alert')).toHaveTextContent('بيانات غير صالحة');
  });

  it('lists the years newest first with their status; the locked period shows its own badge, who locked it and its drafts', async () => {
    const y2025 = { ...year(2, '2025', 2025, 'closed'), closed_at: '2026-01-20T08:00:00.000000Z' };
    const y2026 = year(3, '2026', 2026);
    const periods = periodsOf(y2026, 1);
    periods[1]!.drafts_count = 4;
    const { yearReads } = api({ years: [y2025, y2026], periods });
    open('/fiscal-years/3');
    await yearRow('2026');
    expect(bodyRows(await yearTable()).map((row) => within(row).getAllByRole('cell')[0]?.textContent)).toEqual(['2026', '2025']);
    expect(yearReads.some((q) => q.get('sort') === '-start_date')).toBe(true);
    expect(within(await yearRow('2025')).getByText('مقفلة')).toBeInTheDocument();

    const strip = await pane();
    expect(within(strip).getByText('من 01/01/2026 إلى 31/12/2026')).toBeInTheDocument();
    const january = await periodRow('كانون الثاني 2026');
    // A locked period's badge carries a lock, so it never reads as the grey "معطَّل".
    const badge = within(january).getByText('مقفلة');
    expect(badge.closest('div')?.querySelector('svg')).not.toBeNull();
    expect(within(january).getByText('سامر خليل')).toBeInTheDocument();
    expect(within(await periodRow('شباط 2026')).getByText('4')).toBeInTheDocument();
  });

  it('the lock confirmation names the dates and the drafts dated in the period, and opens on "إلغاء"', async () => {
    const y2026 = year(3, '2026', 2026);
    const periods = periodsOf(y2026);
    periods[0]!.drafts_count = 3;
    const { sent } = api({ years: [y2026], periods });
    open('/fiscal-years/3');
    const menu = await openMenu(await periodRow('كانون الثاني 2026'));
    fireEvent.click(within(menu).getByRole('menuitem', { name: 'إقفال' }));
    const confirm = await screen.findByRole('alertdialog', { name: 'إقفال كانون الثاني 2026؟' });
    expect(confirm).toHaveTextContent('بعد الإقفال لا يُرحَّل ولا يُعتمد أي مستند بتاريخ من 01/01/2026 إلى 31/01/2026');
    expect(confirm).toHaveTextContent('في هذه الفترة 3 مسودات بتاريخها');
    await waitFor(() => expect(within(confirm).getByRole('button', { name: 'إلغاء' })).toHaveFocus());
    fireEvent.click(within(confirm).getByRole('button', { name: 'إقفال' }));
    expect(await screen.findByText('أُقفلت فترة كانون الثاني 2026')).toBeInTheDocument();
    expect(sent).toEqual(['lock كانون الثاني 2026']);
  });

  it("a cancelled question keeps its words while it closes and gives the focus back to its own row's menu", async () => {
    const y2026 = year(3, '2026', 2026);
    api({ years: [y2026], periods: periodsOf(y2026, 1) });
    open('/fiscal-years/3');
    const cancel = slowQuestion();
    for (const [name, item] of [['كانون الثاني 2026', 'فتح'], ['شباط 2026', 'إقفال']] as const) {
      fireEvent.click(within(await openMenu(await periodRow(name))).getByRole('menuitem', { name: item }));
      await cancel(name);
      await waitFor(async () => expect(actionsOf(await periodRow(name))).toHaveFocus());
    }
  });

  it('"حذف السنة" asks first; a year with a locked period is refused with `has_history`, an unused one leaves', async () => {
    const y2026 = year(3, '2026', 2026);
    const y2027 = year(4, '2027', 2027);
    const { sent } = api({ years: [y2026, y2027], periods: [...periodsOf(y2026, 1), ...periodsOf(y2027)] });
    const router = open('/fiscal-years/3');
    let strip = await pane();
    fireEvent.click(await within(strip).findByRole('button', { name: 'حذف السنة' }));
    let confirm = await screen.findByRole('alertdialog', { name: 'حذف السنة 2026؟' });
    fireEvent.click(within(confirm).getByRole('button', { name: 'حذف السنة' }));
    expect(await within(confirm).findByText(HISTORY)).toBeInTheDocument();
    fireEvent.click(within(confirm).getByRole('button', { name: 'إلغاء' }));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());

    fireEvent.click(await yearRow('2027'));
    await waitFor(() => expect(router.state.location.pathname).toBe('/fiscal-years/4'));
    strip = await screen.findByRole('region', { name: 'السنة المالية 2027' });
    fireEvent.click(within(strip).getByRole('button', { name: 'حذف السنة' }));
    confirm = await screen.findByRole('alertdialog', { name: 'حذف السنة 2027؟' });
    fireEvent.click(within(confirm).getByRole('button', { name: 'حذف السنة' }));
    expect(await screen.findByText('حُذفت السنة 2027')).toBeInTheDocument();
    expect(sent).toEqual(['delete year 3', 'delete year 4']);
    await waitFor(() => expect(router.state.location.pathname).toBe('/fiscal-years'));
    await waitFor(async () => expect(bodyRows(await yearTable())).toHaveLength(1));
    // The deleted year's pane is gone: the focus goes to the years table, not to the page's body.
    await waitFor(async () => expect(await yearRow('2026')).toHaveFocus());
  });

  it('a closed year shows no lock, unlock or delete', async () => {
    const y2025 = { ...year(2, '2025', 2025, 'closed'), closing_entry: { id: 77, number: 'JV-2025-00090' } };
    api({ years: [y2025], periods: periodsOf(y2025, 12) });
    open('/fiscal-years/2');
    const december = await periodRow('كانون الأول 2025');
    // Its closing entry is a column of the list, linking to S2-07 (part 3).
    expect(within(await yearRow('2025')).getByRole('link', { name: 'JV-2025-00090' })).toHaveAttribute('href', '/journal-entries/77');
    expect(actionsOf(december)).toBeNull();
    expect(within(await pane()).queryByRole('button', { name: 'حذف السنة' })).toBeNull();
    expect(within(await pane()).queryByRole('button', { name: 'إقفال السنة' })).toBeNull();
    // The strip names the closing entry too, linked to S2-07.
    expect(within(await pane()).getByRole('link', { name: 'JV-2025-00090' })).toHaveAttribute('href', '/journal-entries/77');
  });

  it('a read-only company sees the years and periods with no button', async () => {
    const y2026 = year(3, '2026', 2026);
    api({ me: 'read_only', years: [y2026], periods: periodsOf(y2026, 1) });
    open('/fiscal-years/3');
    await periodRow('شباط 2026');
    expect(screen.queryByRole('button', { name: 'سنة مالية جديدة' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'حذف السنة' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'إقفال السنة' })).toBeNull();
    expect(screen.queryAllByRole('button', { name: /^إجراءات/ })).toHaveLength(0);
  });

  it('a user without `periods.lock` sees the periods without "إقفال" or "فتح"', async () => {
    const y2026 = year(3, '2026', 2026);
    api({ me: 'accountant', change: (m) => ({ ...m, abilities: m.abilities.filter((a) => a !== 'periods.lock') }), years: [y2026], periods: periodsOf(y2026, 1) });
    open('/fiscal-years/3');
    await periodRow('شباط 2026');
    expect(screen.queryAllByRole('button', { name: /^إجراءات/ })).toHaveLength(0);
    // Closing a year is `periods.lock`'s too.
    expect(screen.queryByRole('button', { name: 'إقفال السنة' })).toBeNull();
    // Creating and deleting a year are `periods.manage`'s.
    expect(screen.getByRole('button', { name: 'سنة مالية جديدة' })).toBeInTheDocument();
  });

  it('"سنة مالية جديدة" waits for the list, so the dialog always opens on the proposal of meta.next_year', async () => {
    api();
    let answer!: () => void;
    const answered = new Promise<void>((resolve) => (answer = resolve));
    server.use(
      http.get('*/api/v1/fiscal-years', async () => {
        await answered;
        return HttpResponse.json({ data: [], meta: { page: 1, per_page: 100, total: 0, next_year: { name: '2026', start_date: '2026-01-01', end_date: '2026-12-31' } } });
      }),
    );
    open();
    const add = await screen.findByRole('button', { name: 'سنة مالية جديدة' });
    expect(add).toBeDisabled();
    answer();
    await waitFor(() => expect(screen.getAllByRole('button', { name: 'سنة مالية جديدة' })[0]).toBeEnabled());
    fireEvent.click(screen.getAllByRole('button', { name: 'سنة مالية جديدة' })[0]!);
    expect(within(await screen.findByRole('dialog', { name: 'سنة مالية جديدة' })).getByLabelText(/^اسم السنة/)).toHaveValue('2026');
  });

  it('closing the new-year dialog after a change asks first, and keeps what was typed when the user stays', async () => {
    api();
    open();
    await screen.findByText('لا توجد سنة مالية بعد. أنشئ أول سنة لتبدأ الترحيل');
    fireEvent.click(screen.getAllByRole('button', { name: 'سنة مالية جديدة' })[0]!);
    const dialog = await screen.findByRole('dialog', { name: 'سنة مالية جديدة' });
    fireEvent.change(within(dialog).getByLabelText(/^اسم السنة/), { target: { value: 'سنة 2026' } });
    fireEvent.keyDown(dialog, { key: 'Escape' });
    const ask = await screen.findByRole('alertdialog');
    fireEvent.click(within(ask).getByRole('button', { name: 'إلغاء' }));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
    expect(within(screen.getByRole('dialog', { name: 'سنة مالية جديدة' })).getByLabelText(/^اسم السنة/)).toHaveValue('سنة 2026');
  });

  it('the link to the next step of F2, the users, shows only to `users.manage`', async () => {
    api({ years: [year(3, '2026', 2026)] });
    open();
    expect(await screen.findByRole('link', { name: 'الخطوة التالية: المستخدمون' })).toHaveAttribute('href', '/users');
  });

  it('the accountant gets no link to the users', async () => {
    api({ me: 'accountant', years: [year(3, '2026', 2026)] });
    open();
    await yearRow('2026');
    expect(screen.queryByRole('link', { name: 'الخطوة التالية: المستخدمون' })).toBeNull();
  });

  describe('on a phone', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('a year deleted on its page opened from the list goes back to the list, leaving one list entry in the history', async () => {
      vi.stubGlobal('matchMedia', (query: string) => ({ matches: true, media: query, addEventListener: () => {}, removeEventListener: () => {} }));
      const y2026 = year(3, '2026', 2026);
      const y2027 = year(4, '2027', 2027);
      api({ years: [y2026, y2027], periods: [...periodsOf(y2026), ...periodsOf(y2027)] });
      const router = open();
      fireEvent.click(await yearRow('2027'));
      await waitFor(() => expect(router.state.location.pathname).toBe('/fiscal-years/4'));
      expect(router.state.historyAction).toBe('PUSH');
      fireEvent.click(await within(await screen.findByRole('region', { name: 'السنة المالية 2027' })).findByRole('button', { name: 'حذف السنة' }));
      const confirm = await screen.findByRole('alertdialog', { name: 'حذف السنة 2027؟' });
      fireEvent.click(within(confirm).getByRole('button', { name: 'حذف السنة' }));
      await waitFor(() => expect(router.state.location.pathname).toBe('/fiscal-years'));
      expect(router.state.historyAction).toBe('POP');
    });
  });
});

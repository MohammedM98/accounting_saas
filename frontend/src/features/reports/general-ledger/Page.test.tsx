import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeAll, describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { meAnswers, type MeAnswer } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S2-09 General ledger (docs/screens/S2.md, PK-05-P4-06), on the API of PK-05-P3-10 mocked as it
// answers: `GET /api/v1/reports/general-ledger` gives one page of lines with their running balance and
// the strip's figures in `meta`; a range over 366 days is 422 `validation_failed` on `filter.date_to`.
// Every figure on the screen is the mock's: the screen adds nothing up. The server half of each example
// is backend/tests/Feature/Accounting/GeneralLedgerTest.php.

beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});

type Line = {
  journal_entry_id: number;
  line_no: number;
  entry_date: string;
  number: string;
  description: string;
  partner: { id: number; name: string } | null;
  cost_center: { id: number; code: string; name: string } | null;
  base_debit: string;
  base_credit: string;
  balance: string;
  balance_side: 'debit' | 'credit' | null;
};

type Figures = {
  opening_balance: string;
  opening_side: 'debit' | 'credit' | null;
  period_debit: string;
  period_credit: string;
  closing_balance: string;
  closing_side: 'debit' | 'credit' | null;
};

const CASH = { id: 1101, code: '1101', name_ar: 'الصندوق الرئيسي', type: 'asset', normal_balance: 'debit', is_group: false, is_control: false };
const RECEIVABLES = { ...CASH, id: 1102, code: '1102', name_ar: 'ذمم العملاء', is_control: true };
const PARTNERS = [{ id: 71, code: 'C-001', name: 'شركة الأمل' }, { id: 72, code: 'C-002', name: 'مخبز السلام' }];

const line = (id: number, date: string, debit: string, credit: string, balance: string, description = `حركة ${id}`): Line => ({
  journal_entry_id: id,
  line_no: 1,
  entry_date: date,
  number: `JV-2026-${String(id).padStart(5, '0')}`,
  description,
  partner: null,
  cost_center: null,
  base_debit: debit,
  base_credit: credit,
  balance,
  balance_side: 'debit',
});

/** The cash account of part 8: 500.00 debit before March, then 200.00 in and 50.00 out. */
const MARCH = {
  lines: [line(1, '2026-03-05', '200.0000', '0.0000', '700.0000', 'إيداع نقدي'), line(2, '2026-03-12', '0.0000', '50.0000', '650.0000', 'مصروف نثري')],
  figures: { opening_balance: '500.0000', opening_side: 'debit', period_debit: '200.0000', period_credit: '50.0000', closing_balance: '650.0000', closing_side: 'debit' } as Figures,
};

/** Today in the company's time zone, `back` days earlier. */
function day(back = 0) {
  const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Hebron' }).format(new Date());
  const date = new Date(`${today}T00:00:00Z`);
  date.setUTCDate(date.getUTCDate() - back);
  return date.toISOString().slice(0, 10);
}

const YEAR = day().slice(0, 4);
const FISCAL_YEAR = { id: 7, name: YEAR, start_date: `${YEAR}-01-01`, end_date: `${YEAR}-12-31`, status: 'open', closed_at: null, closed_by: null, closing_entry: null };
/** The period that holds today, as the server cuts it: a span the screen could not work out itself. */
const PERIOD = { id: 70, fiscal_year_id: 7, number: 3, name: 'الفترة الحالية', start_date: day(3), end_date: day(-2), status: 'open', locked_at: null, locked_by: null, drafts_count: 0 };

type Options = { me?: MeAnswer; lines?: Line[]; figures?: Figures; perPage?: number };

function api({ me = 'accountant', lines = MARCH.lines, figures = MARCH.figures }: Options = {}) {
  const reads: URLSearchParams[] = [];
  const exports: URLSearchParams[] = [];
  const periodReads: URLSearchParams[] = [];
  const partnerReads: URLSearchParams[] = [];
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json(meAnswers[me])),
    http.get('*/api/v1/fiscal-years', () => HttpResponse.json({ data: [FISCAL_YEAR], meta: { page: 1, per_page: 100, total: 1, next_year: { name: '', start_date: '', end_date: '' } } })),
    http.get('*/api/v1/periods', ({ request }) => {
      periodReads.push(new URL(request.url).searchParams);
      return HttpResponse.json({ data: [PERIOD] });
    }),
    http.get('*/api/v1/accounts/:id', ({ params }) => {
      const found = [CASH, RECEIVABLES].find((account) => String(account.id) === params.id);
      return found ? HttpResponse.json({ data: { ...found, is_active: true } }) : HttpResponse.json({ message: '', code: 'not_found' }, { status: 404 });
    }),
    http.get('*/api/v1/accounts', () => HttpResponse.json({ data: [CASH, RECEIVABLES].map((account) => ({ ...account, is_active: true })), meta: { page: 1, per_page: 25, total: 2 } })),
    http.get('*/api/v1/partners/:id', ({ params }) => HttpResponse.json({ data: PARTNERS.find((partner) => String(partner.id) === params.id) })),
    http.get('*/api/v1/partners', ({ request }) => {
      partnerReads.push(new URL(request.url).searchParams);
      return HttpResponse.json({ data: PARTNERS, meta: { page: 1, per_page: 25, total: PARTNERS.length } });
    }),
    http.get('*/api/v1/cost-centers', () => HttpResponse.json({ data: [], meta: { page: 1, per_page: 25, total: 0 } })),
    http.get('*/api/v1/reports/general-ledger/export', ({ request }) => {
      exports.push(new URL(request.url).searchParams);
      return new HttpResponse('%PDF', { headers: { 'Content-Type': 'application/pdf', 'Content-Disposition': 'attachment; filename="ledger.pdf"' } });
    }),
    http.get('*/api/v1/reports/general-ledger', ({ request }) => {
      const q = new URL(request.url).searchParams;
      reads.push(q);
      const from = q.get('filter[date_from]')!;
      const to = q.get('filter[date_to]')!;
      if ((Date.parse(to) - Date.parse(from)) / 86_400_000 + 1 > 366) {
        return HttpResponse.json({ message: 'البيانات المدخلة غير صحيحة', code: 'validation_failed', errors: { 'filter.date_to': ['الفترة 366 يوماً على الأكثر'] } }, { status: 422 });
      }
      const page = Number(q.get('page') ?? 1);
      const perPage = Number(q.get('per_page') ?? 100);
      const shown = lines.slice((page - 1) * perPage, page * perPage);
      // The balance just before the page's first line: the line before it, or the opening balance.
      const before = page === 1 ? { balance: figures.opening_balance, balance_side: figures.opening_side } : lines[(page - 1) * perPage - 1]!;
      return HttpResponse.json({
        data: shown,
        meta: {
          page, per_page: perPage, total: lines.length, currency_code: 'ILS', account: CASH, ...figures,
          page_opening_balance: before.balance, page_opening_side: before.balance_side,
        },
      });
    }),
  );
  return { reads, exports, periodReads, partnerReads };
}

function open(path: string) {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

const MARCH_PATH = '/reports/general-ledger?account_id=1101&date_from=2026-03-01&date_to=2026-03-31';
const table = () => screen.findByRole('table', { name: 'حركات الحساب' }, { timeout: 5000 });
const bar = () => screen.getByRole('form', { name: 'خيارات التقرير' });
const rowOf = (within_: HTMLElement, text: string) => within(within_).getByText(text).closest('tr')!;

describe('S2-09 General ledger', () => {
  it('Given a cash account with an opening balance of 500.00 debit and two March entries (debit 200.00, then credit 50.00), when March is shown, then the opening row reads 500.00 مدين, the lines read 700.00 and 650.00, and the closing balance is 650.00 مدين, all from the API', async () => {
    const { reads } = api();
    open(MARCH_PATH);
    const lines = await table();
    expect(rowOf(lines, 'رصيد افتتاحي')).toHaveTextContent(/500\.00.*مدين/);
    expect(rowOf(lines, 'إيداع نقدي')).toHaveTextContent(/700\.00.*مدين/);
    expect(rowOf(lines, 'مصروف نثري')).toHaveTextContent(/650\.00.*مدين/);
    expect(rowOf(lines, 'رصيد ختامي')).toHaveTextContent(/650\.00.*مدين/);
    // The lines in the API's order, between the opening and the closing row.
    const order = within(lines).getAllByRole('row').map((row) => row.textContent ?? '');
    expect(order.findIndex((text) => text.includes('رصيد افتتاحي'))).toBeLessThan(order.findIndex((text) => text.includes('إيداع نقدي')));
    expect(order.findIndex((text) => text.includes('مصروف نثري'))).toBeLessThan(order.findIndex((text) => text.includes('رصيد ختامي')));
    // The number opens S2-07.
    expect(within(lines).getByRole('link', { name: 'JV-2026-00001' })).toHaveAttribute('href', '/journal-entries/1');
    // The strip: the account, its type and the four figures with their sides, as the API gave them.
    const strip = screen.getByRole('group', { name: 'أرصدة الحساب' });
    expect(screen.getByText('الصندوق الرئيسي', { selector: '[data-region="strip"] *' })).toBeInTheDocument();
    expect(document.querySelector('[data-region="strip"]')).toHaveTextContent('أصول');
    expect(strip).toHaveTextContent(/الرصيد الافتتاحي.*500\.00.*مدين/);
    expect(strip).toHaveTextContent(/حركة المدين.*200\.00/);
    expect(strip).toHaveTextContent(/حركة الدائن.*50\.00/);
    expect(strip).toHaveTextContent(/الرصيد الختامي.*650\.00.*مدين/);
    // One read, with the address's choices under the filter names of C4.
    expect(reads).toHaveLength(1);
    expect(reads[0]!.get('filter[account_id]')).toBe('1101');
    expect(reads[0]!.get('filter[date_from]')).toBe('2026-03-01');
    expect(reads[0]!.get('filter[date_to]')).toBe('2026-03-31');
    expect(reads[0]!.get('per_page')).toBe('100');
  });

  it('Given a draft entry on the account, when the ledger is shown, then the draft does not appear', async () => {
    // The server leaves drafts out (only posted and reversed entries count); the screen shows its lines and nothing else.
    api();
    open(MARCH_PATH);
    const lines = await table();
    expect(within(lines).queryByText(/مسودة/)).toBeNull();
    // The opening row, two lines and the closing row: four body rows.
    expect(within(lines).getAllByRole('row')).toHaveLength(5);
  });

  it('Given a range of 400 days, when "عرض" runs, then it is refused with validation_failed beside the end date', async () => {
    const { reads } = api();
    open(MARCH_PATH);
    await table();
    const to = within(bar()).getByRole('textbox', { name: 'إلى' });
    fireEvent.change(within(bar()).getByRole('textbox', { name: 'من' }), { target: { value: '01/01/2026' } });
    fireEvent.change(to, { target: { value: '04/02/2027' } });
    fireEvent.click(within(bar()).getByRole('button', { name: 'عرض' }));
    await waitFor(() => expect(within(bar()).getByRole('textbox', { name: 'إلى' })).toHaveAccessibleDescription('الفترة 366 يوماً على الأكثر'));
    expect(reads.at(-1)!.get('filter[date_to]')).toBe('2027-02-04');
    // The bar keeps its choices.
    expect(within(bar()).getByRole('textbox', { name: 'من' })).toHaveValue('01/01/2026');
  });

  it('Given 250 lines in the range, when page 2 opens, then its first running balance continues from page_opening_balance', async () => {
    const many = Array.from({ length: 250 }, (_, i) => line(i + 1, '2026-03-10', '10.0000', '0.0000', `${(500 + (i + 1) * 10).toFixed(4)}`));
    const { reads } = api({ lines: many, figures: { ...MARCH.figures, period_debit: '2500.0000', period_credit: '0.0000', closing_balance: '3000.0000' } });
    open(MARCH_PATH);
    let lines = await table();
    // Page 1 opens on the opening balance and has no closing row: more pages follow.
    expect(rowOf(lines, 'رصيد افتتاحي')).toHaveTextContent('500.00');
    expect(within(lines).queryByText('رصيد ختامي')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'الصفحة التالية' }));
    await waitFor(() => expect(within(screen.getByRole('table', { name: 'حركات الحساب' })).getByText('حركة 101')).toBeInTheDocument());
    lines = screen.getByRole('table', { name: 'حركات الحساب' });
    // The page's first row is the server's balance before it, and its first line goes on from it.
    const rows = within(lines).getAllByRole('row');
    expect(rows[1]).toHaveTextContent(/رصيد بداية الصفحة.*1,500\.00.*مدين/);
    expect(rows[2]).toHaveTextContent(/حركة 101.*1,510\.00/);
    expect(reads.at(-1)!.get('page')).toBe('2');
  });

  it('Given a data-entry user, when they open the ledger, then the 403 page shows (refused: no reports.view)', async () => {
    const { reads } = api({ me: 'data_entry' });
    open(MARCH_PATH);
    expect(await screen.findByText(/لا تملك صلاحية/, undefined, { timeout: 5000 })).toBeInTheDocument();
    expect(reads).toHaveLength(0);
  });

  it('nothing reloads until عرض is pressed', async () => {
    const { reads } = api();
    const router = open(MARCH_PATH);
    await table();
    expect(reads).toHaveLength(1);
    // Choosing: other dates, a quick choice. Nothing is asked, and the address keeps the shown report.
    fireEvent.change(within(bar()).getByRole('textbox', { name: 'إلى' }), { target: { value: '15/03/2026' } });
    fireEvent.click(within(bar()).getByRole('button', { name: 'هذه السنة المالية' }));
    fireEvent.change(within(bar()).getByRole('textbox', { name: 'إلى' }), { target: { value: '20/03/2026' } });
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(reads).toHaveLength(1);
    expect(router.state.location.search).toBe('?account_id=1101&date_from=2026-03-01&date_to=2026-03-31');
    // "عرض" applies the bar: the address and the one new read follow.
    fireEvent.click(within(bar()).getByRole('button', { name: 'عرض' }));
    await waitFor(() => expect(reads).toHaveLength(2));
    expect(reads[1]!.get('filter[date_from]')).toBe(`${YEAR}-01-01`);
    expect(reads[1]!.get('filter[date_to]')).toBe('2026-03-20');
    expect(router.state.location.search).toContain('date_to=2026-03-20');
  });

  it('opens on the shell\'s fiscal year with no account, asks for one, and reads nothing until it is chosen', async () => {
    const { reads } = api();
    open('/reports/general-ledger');
    expect(await screen.findByText('اختر حساباً وفترة لعرض دفتر الأستاذ', undefined, { timeout: 5000 })).toBeInTheDocument();
    await waitFor(() => expect(within(bar()).getByRole('textbox', { name: 'من' })).toHaveValue(`01/01/${YEAR}`));
    expect(within(bar()).getByRole('textbox', { name: 'إلى' })).toHaveValue(`31/12/${YEAR}`);
    await waitFor(() => expect(within(bar()).getByRole('combobox', { name: 'الحساب' })).toHaveFocus());
    // The currency view is the base currency, and cannot be changed in version 1.
    expect(within(bar()).getByRole('combobox', { name: 'العملة' })).toBeDisabled();
    expect(within(bar()).getByRole('combobox', { name: 'العملة' })).toHaveTextContent('عملة الأساس');
    // "عرض" without an account asks for nothing.
    fireEvent.click(within(bar()).getByRole('button', { name: 'عرض' }));
    expect(reads).toHaveLength(0);
    // An account chosen, then "عرض".
    const account = within(bar()).getByRole('combobox', { name: 'الحساب' });
    fireEvent.change(account, { target: { value: '1101' } });
    fireEvent.click(await screen.findByRole('option', { name: /الصندوق الرئيسي/ }, { timeout: 3000 }));
    fireEvent.click(within(bar()).getByRole('button', { name: 'عرض' }));
    await table();
    expect(reads).toHaveLength(1);
    expect(reads[0]!.get('filter[date_from]')).toBe(`${YEAR}-01-01`);
  });

  it('takes "هذه الفترة" from the server\'s periods of the shell\'s year', async () => {
    const { periodReads } = api();
    open(MARCH_PATH);
    await table();
    // Offered once the server has given the year's periods.
    await waitFor(() => expect(within(bar()).getByRole('button', { name: 'هذه الفترة' })).toBeEnabled());
    fireEvent.click(within(bar()).getByRole('button', { name: 'هذه الفترة' }));
    await waitFor(() => expect(within(bar()).getByRole('textbox', { name: 'من' })).toHaveValue(PERIOD.start_date.split('-').reverse().join('/')));
    expect(within(bar()).getByRole('textbox', { name: 'إلى' })).toHaveValue(PERIOD.end_date.split('-').reverse().join('/'));
    expect(periodReads.length).toBeGreaterThan(0);
    expect(periodReads.every((q) => q.get('filter[fiscal_year_id]') === '7')).toBe(true);
  });

  it('shows the strip and "لا حركات في هذه الفترة" for an account with no line in the range', async () => {
    api({ lines: [], figures: { opening_balance: '500.0000', opening_side: 'debit', period_debit: '0.0000', period_credit: '0.0000', closing_balance: '500.0000', closing_side: 'debit' } });
    open(MARCH_PATH);
    expect(await screen.findByText('لا حركات في هذه الفترة', undefined, { timeout: 5000 })).toBeInTheDocument();
    expect(screen.getByRole('group', { name: 'أرصدة الحساب' })).toHaveTextContent(/الرصيد الختامي.*500\.00.*مدين/);
  });

  it('Excel and PDF download every line of the shown report from the export route', async () => {
    URL.createObjectURL ??= () => 'blob:ledger';
    URL.revokeObjectURL ??= () => {};
    const { exports } = api();
    open(MARCH_PATH);
    await table();
    fireEvent.click(screen.getByRole('button', { name: 'Excel' }));
    await waitFor(() => expect(exports).toHaveLength(1));
    // The file buttons stay off until the Excel download ends (one file at a time), so wait for PDF to come back on.
    await waitFor(() => expect(screen.getByRole('button', { name: 'PDF' })).toBeEnabled());
    fireEvent.click(screen.getByRole('button', { name: 'PDF' }));
    await waitFor(() => expect(exports).toHaveLength(2));
    expect(exports.map((q) => q.get('format'))).toEqual(['xlsx', 'pdf']);
    for (const q of exports) {
      expect(q.get('filter[account_id]')).toBe('1101');
      expect(q.get('filter[date_from]')).toBe('2026-03-01');
      expect(q.get('filter[date_to]')).toBe('2026-03-31');
      expect(q.has('page')).toBe(false);
    }
  });

  it('Ctrl+P prints the shown report as the export PDF, and Ctrl+Shift+P is left to the browser', async () => {
    URL.createObjectURL ??= () => 'blob:ledger';
    URL.revokeObjectURL ??= () => {};
    const { exports } = api();
    open(MARCH_PATH);
    await table();
    // fireEvent answers false when the page called preventDefault.
    expect(fireEvent.keyDown(document, { key: 'P', code: 'KeyP', ctrlKey: true, shiftKey: true })).toBe(true);
    expect(fireEvent.keyDown(document, { key: 'p', code: 'KeyP', ctrlKey: true })).toBe(false);
    await waitFor(() => expect(document.querySelector('iframe[data-print-frame]')).not.toBeNull());
    expect(exports).toHaveLength(1);
    expect(exports[0]!.get('format')).toBe('pdf');
    expect(exports[0]!.get('filter[account_id]')).toBe('1101');
    expect(exports[0]!.has('page')).toBe(false);
  });

  // A picker with a value adds its code to the label in the box's name.
  const partnerBox = () => within(bar()).queryByRole('combobox', { name: /^العميل \/ المورد/ });
  const chooseAccount = async (name: RegExp) => {
    fireEvent.click(within(bar()).getByRole('combobox', { name: /^الحساب/ }));
    fireEvent.click(await screen.findByRole('option', { name }));
  };

  it('the partner filter shows for a control account only, lists its parties, and goes to the report and its files', async () => {
    URL.createObjectURL ??= () => 'blob:ledger';
    URL.revokeObjectURL ??= () => {};
    const { reads, exports, partnerReads } = api({ lines: [{ ...line(1, '2026-03-05', '200.0000', '0.0000', '200.0000', 'فاتورة آذار'), partner: PARTNERS[0]! }] });
    const router = open(MARCH_PATH);
    await table();
    await waitFor(() => expect(within(bar()).getByRole('combobox', { name: /^الحساب/ })).toHaveValue('الصندوق الرئيسي'));
    expect(partnerBox()).toBeNull();
    await chooseAccount(/ذمم العملاء/);
    fireEvent.click(await waitFor(() => partnerBox()!));
    fireEvent.click(await screen.findByRole('option', { name: /شركة الأمل/ }));
    expect(partnerReads[0]!.get('filter[control_account_id]')).toBe('1102');
    // A switched-off party keeps its movements: the filter offers it too.
    expect(partnerReads[0]!.has('filter[is_active]')).toBe(false);
    // Nothing is asked before "عرض".
    expect(reads).toHaveLength(1);
    fireEvent.click(within(bar()).getByRole('button', { name: 'عرض' }));
    await waitFor(() => expect(reads).toHaveLength(2));
    expect(reads[1]!.get('filter[account_id]')).toBe('1102');
    expect(reads[1]!.get('filter[partner_id]')).toBe('71');
    expect(router.state.location.search).toContain('partner_id=71');
    // The line's partner in its column.
    const lines = await table();
    expect(within(lines).getByRole('columnheader', { name: 'العميل / المورد' })).toBeInTheDocument();
    expect(rowOf(lines, 'فاتورة آذار')).toHaveTextContent('شركة الأمل');
    fireEvent.click(screen.getByRole('button', { name: 'Excel' }));
    await waitFor(() => expect(exports).toHaveLength(1));
    expect(exports[0]!.get('filter[partner_id]')).toBe('71');
  });

  it('a ledger opened for one party shows it in the bar, and another account drops it', async () => {
    const { reads } = api();
    open('/reports/general-ledger?account_id=1102&date_from=2026-03-01&date_to=2026-03-31&partner_id=72');
    await table();
    expect(reads[0]!.get('filter[partner_id]')).toBe('72');
    await waitFor(() => expect(partnerBox()).toHaveValue('مخبز السلام'));
    await chooseAccount(/الصندوق الرئيسي/);
    await waitFor(() => expect(partnerBox()).toBeNull());
    fireEvent.click(within(bar()).getByRole('button', { name: 'عرض' }));
    await waitFor(() => expect(reads).toHaveLength(2));
    expect(reads[1]!.has('filter[partner_id]')).toBe(false);
  });

  it('a party the server refuses is said beside its filter', async () => {
    api();
    const message = 'العميل أو المورد غير موجود';
    server.use(http.get('*/api/v1/reports/general-ledger', () => HttpResponse.json({ message: 'البيانات المدخلة غير صحيحة', code: 'validation_failed', errors: { 'filter.partner_id': [message] } }, { status: 422 })));
    open('/reports/general-ledger?account_id=1102&date_from=2026-03-01&date_to=2026-03-31&partner_id=72');
    await waitFor(() => expect(partnerBox()).toHaveAccessibleDescription(message));
  });
});

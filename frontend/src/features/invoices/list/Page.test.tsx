import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeAll, beforeEach, describe, expect, it, onTestFinished, vi } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { slowQuestion } from '@/test/closing';
import { meAnswers } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S3-05 Sales invoices list (docs/screens/S3.md, PK-07-P4-01) on the API of PK-07-P3-05 mocked as it
// answers (decision 158): `GET /api/v1/invoices?filter[type]=sales` pages, sorts and filters on the server,
// gives a draft's number, base total and open balance as null, and `meta.stats` with each figure {value,
// previous, change}; `DELETE …/{id}` deletes a draft or answers 409 `document_not_draft`; `GET …/export`,
// `…/print` and `…/{id}/export` give files. The screen calculates nothing: every total, comparison,
// "متأخرة" and open balance is the API's.

// Radix Select asks the browser for these; jsdom has none.
beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});
// The switch "عرض الإحصاءات" and the columns are kept in the browser: each case starts afresh.
beforeEach(() => localStorage.clear());

type Status = 'draft' | 'approved' | 'partially_paid' | 'paid' | 'cancelled';
type Invoice = {
  id: number;
  type: 'sales';
  number: string | null;
  status: Status;
  invoice_date: string;
  due_date: string | null;
  partner: { id: number; code: string; name: string };
  currency: { id: number; code: string; decimal_places: number };
  exchange_rate: string;
  total: string;
  paid_amount: string;
  returned_total: string;
  open_balance: string | null;
  base_total: string | null;
  base_open_balance: string | null;
  is_overdue: boolean;
  days_overdue: number;
  reference: null;
  original_invoice: null;
  branch: { id: number; name: string } | null;
  created_by: { id: number; name: string };
  approved_at: string | null;
};

const approved = (id: number, extra: Partial<Invoice> = {}): Invoice => ({
  id,
  type: 'sales',
  number: `SI-2026-${String(id).padStart(5, '0')}`,
  status: 'approved',
  invoice_date: '2026-03-05',
  due_date: '2026-04-04',
  partner: { id: 100 + id, code: `C-${id}`, name: `عميل رقم ${id}` },
  currency: { id: 1, code: 'ILS', decimal_places: 2 },
  exchange_rate: '1.00000000',
  total: '1160.0000',
  paid_amount: '0.0000',
  returned_total: '0.0000',
  open_balance: '1160.0000',
  base_total: '1160.0000',
  base_open_balance: '1160.0000',
  is_overdue: false,
  days_overdue: 0,
  reference: null,
  original_invoice: null,
  branch: { id: 1, name: 'الفرع الرئيسي' },
  created_by: { id: 1, name: 'سامر خليل' },
  approved_at: '2026-03-05T09:30:00Z',
  ...extra,
});

const draft = (id: number, extra: Partial<Invoice> = {}): Invoice =>
  approved(id, { number: null, status: 'draft', open_balance: null, base_total: null, base_open_balance: null, approved_at: null, ...extra });

const YEAR = { id: 7, name: '2026', start_date: '2026-01-01', end_date: '2026-12-31', status: 'open', closed_at: null, closed_by: null, closing_entry: null };

type Figure = { value: string | number; previous: string | number | null; change: string | null };
const STATS: Record<string, Figure> = {
  count: { value: 12, previous: 10, change: '20.00' },
  invoiced: { value: '18250.5000', previous: '24333.9900', change: '-25.00' },
  collected: { value: '4100.0000', previous: '0.0000', change: null },
  overdue: { value: '760.0000', previous: null, change: null },
  overdue_count: { value: 3, previous: null, change: null },
};

function api(invoices: Invoice[], { me = meAnswers.owner, stats = STATS } = {}) {
  const state = { invoices: invoices.map((i) => ({ ...i })) };
  const calls: string[] = [];
  const sent: string[] = [];
  const file = (name: string) => new HttpResponse('file', { headers: { 'Content-Type': 'application/octet-stream', 'Content-Disposition': `attachment; filename="${name}"` } });
  const asked = (request: Request) => decodeURIComponent(new URL(request.url).search);
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json(me)),
    http.get('*/api/v1/fiscal-years', () => HttpResponse.json({ data: [YEAR], meta: { page: 1, per_page: 100, total: 1, next_year: { name: '', start_date: '', end_date: '' } } })),
    http.get('*/api/v1/currencies', () =>
      HttpResponse.json({ data: [{ id: 1, code: 'ILS', name_ar: 'شيكل' }, { id: 2, code: 'USD', name_ar: 'دولار أمريكي' }], meta: { page: 1, per_page: 100, total: 2 } }),
    ),
    http.get('*/api/v1/invoices/export', ({ request }) => (sent.push(`export ${asked(request)}`), file('invoices.xlsx'))),
    http.get('*/api/v1/invoices/print', ({ request }) => (sent.push(`print ${asked(request)}`), file('invoices.pdf'))),
    http.get('*/api/v1/invoices/:id/export', ({ params, request }) => (sent.push(`pdf ${String(params.id)} ${asked(request)}`), file('invoice.pdf'))),
    http.get('*/api/v1/invoices', ({ request }) => {
      calls.push(asked(request));
      const q = new URL(request.url).searchParams;
      let rows = state.invoices;
      if (q.get('filter[status]')) rows = rows.filter((i) => i.status === q.get('filter[status]'));
      if (q.get('filter[overdue]') === '1') rows = rows.filter((i) => i.is_overdue);
      if (q.get('search')) rows = rows.filter((i) => i.partner.name.includes(q.get('search')!));
      const n = Number(q.get('page') ?? '1');
      const per = Number(q.get('per_page') ?? '25');
      return HttpResponse.json({ data: rows.slice((n - 1) * per, n * per), meta: { page: n, per_page: per, total: rows.length, currency_code: 'ILS', stats } });
    }),
    http.delete('*/api/v1/invoices/:id', ({ params }) => {
      sent.push(`delete ${String(params.id)}`);
      const row = state.invoices.find((i) => String(i.id) === params.id);
      if (!row) return HttpResponse.json({ message: 'غير موجود', code: 'not_found' }, { status: 404 });
      if (row.status !== 'draft') return HttpResponse.json({ message: 'الفاتورة ليست مسودة', code: 'document_not_draft' }, { status: 409 });
      state.invoices = state.invoices.filter((i) => i !== row);
      return HttpResponse.json({ data: { id: row.id, deleted: true } });
    }),
  );
  return { state, calls, sent };
}

function open(path = '/sales-invoices') {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

/** What jsdom lacks for a saved or printed file; returns the names saved. */
function files() {
  const saved: string[] = [];
  const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (this: HTMLAnchorElement) {
    saved.push(this.download);
  });
  URL.createObjectURL ??= () => 'blob:invoices';
  URL.revokeObjectURL ??= () => {};
  onTestFinished(() => {
    click.mockRestore();
    document.querySelector('iframe[data-print-frame]')?.remove();
  });
  return saved;
}

const MARCH = '/sales-invoices?filter[date_from]=2026-03-01&filter[date_to]=2026-03-31&filter[branch_id]=';
const table = () => screen.findByRole('table', { name: 'فواتير المبيعات' });
const bodyRows = (t: HTMLElement) => within(t).getAllByRole('row').filter((row) => row.closest('tbody'));
const rowOf = async (text: string) => bodyRows(await table()).find((row) => row.textContent?.includes(text))!;
const strip = () => screen.findByRole('group', { name: 'إحصاءات القائمة' });
const tile = (figures: HTMLElement, label: string) => within(figures).getByText(label).closest('div')!;
const bar = () => screen.findByRole('toolbar', { name: 'إجراءات على الصفوف المحددة' });
const tick = async (text: string) => fireEvent.click(within(await rowOf(text)).getByRole('checkbox'));
const openMenu = (row: HTMLElement) => {
  fireEvent.pointerDown(within(row).getByRole('button', { name: /^إجراءات/ }), { button: 0, ctrlKey: false });
  return screen.findByRole('menu');
};
const menuItems = (menu: HTMLElement) => within(menu).getAllByRole('menuitem').map((item) => item.textContent);

describe('S3-05 Sales invoices list', () => {
  it('Given an approved invoice due 10/03/2026 with 400.00 of 1,160.00 paid, when the list opens on 15/03/2026, then the row shows مدفوعة جزئياً with the badge متأخرة and an open balance of 760.00, all from the API', async () => {
    // 700.00, not 760.00, would be a sum of the browser's: the mock's figure is the one shown.
    api([approved(1, { status: 'partially_paid', due_date: '2026-03-10', paid_amount: '400.0000', open_balance: '760.0000', is_overdue: true, days_overdue: 5 }), approved(2, { total: '500.0000', open_balance: '123.4500' })]);
    open(MARCH);
    const row = await rowOf('SI-2026-00001');
    for (const text of ['مدفوعة جزئياً', 'متأخرة', '10/03/2026', '1,160.00', '400.00', '760.00']) expect(row).toHaveTextContent(text);
    const second = await rowOf('SI-2026-00002');
    expect(second).toHaveTextContent('123.45');
    expect(second).not.toHaveTextContent('متأخرة');
  });

  it('Given an approved invoice, when its row is clicked, then S3-09 opens, never S3-06', async () => {
    api([approved(5), draft(6)]);
    const router = open(MARCH);
    fireEvent.click(await rowOf('SI-2026-00005'));
    await waitFor(() => expect(router.state.location.pathname).toBe('/invoices/5'));
    // A page of its own until PK-07-P4-05, never the 404.
    expect(await screen.findByRole('heading', { level: 1, name: 'فواتير المبيعات' })).toBeInTheDocument();
  });

  it('Given two drafts and one approved invoice ticked, when the bulk bar shows, then "حذف المسودات" is disabled: delete drafts is disabled when an approved row is ticked', async () => {
    api([draft(1), draft(2), approved(3)]);
    open(MARCH);
    for (const name of ['عميل رقم 1', 'عميل رقم 2', 'عميل رقم 3']) await tick(name);
    const remove = within(await bar()).getByRole('button', { name: 'حذف المسودات' });
    expect(remove).toBeDisabled();
    await tick('عميل رقم 3');
    await waitFor(() => expect(remove).toBeEnabled());
  });

  it('Given the filtered range is March, when the strip loads, then "إجمالي المفوتر" compares March with February under "عن الفترة السابقة"', async () => {
    const { calls } = api([approved(1)]);
    open(MARCH);
    const figures = await strip();
    expect(calls[0]).toBe('?page=1&per_page=25&sort=-invoice_date&filter[date_from]=2026-03-01&filter[date_to]=2026-03-31&filter[type]=sales');
    const invoiced = tile(figures, 'إجمالي المفوتر');
    expect(invoiced).toHaveTextContent('18,250.50');
    expect(invoiced).toHaveTextContent('عن الفترة السابقة');
    expect(within(invoiced).getByText('-25.00%').closest('[dir="ltr"]')).not.toBeNull();
    // More invoices is signed; a figure whose earlier range was zero has no percentage.
    expect(tile(figures, 'عدد الفواتير')).toHaveTextContent('+20.00%');
    expect(tile(figures, 'المحصَّل')).toHaveTextContent('—');
    // As of today: the count in the note, no comparison.
    const overdue = tile(figures, 'المتأخر');
    expect(overdue).toHaveTextContent('760.00');
    expect(overdue).toHaveTextContent('3 فواتير');
    expect(overdue).not.toHaveTextContent('عن الفترة السابقة');
  });

  it('Given a viewer, when the list opens, then there is no "فاتورة مبيعات جديدة" and no row menu change; print and export are there', async () => {
    api([approved(1), draft(2)], { me: meAnswers.viewer });
    const router = open(MARCH);
    const row = await rowOf('SI-2026-00001');
    expect(screen.queryByRole('link', { name: 'فاتورة مبيعات جديدة' })).toBeNull();
    expect(screen.getByRole('button', { name: 'تصدير' })).toBeInTheDocument();
    expect(menuItems(await openMenu(row))).toEqual(['طباعة']);
    fireEvent.keyDown(screen.getByRole('menu'), { key: 'Escape' });
    await waitFor(() => expect(screen.queryByRole('menu')).toBeNull());
    const second = await rowOf('عميل رقم 2');
    expect(within(second).queryByRole('button', { name: /^إجراءات/ })).toBeNull();
    fireEvent.click(within(second).getByRole('checkbox'));
    expect(within(await bar()).getAllByRole('button').map((b) => b.textContent || b.getAttribute('aria-label'))).toEqual(['طباعة', 'تصدير', 'إلغاء التحديد']);
    // A draft opens the view for who may not change it.
    fireEvent.click(second);
    await waitFor(() => expect(router.state.location.pathname).toBe('/invoices/2'));
  });

  it('the strip hides with its switch', async () => {
    api([approved(1)]);
    open(MARCH);
    await strip();
    fireEvent.click(screen.getByRole('switch', { name: 'عرض الإحصاءات' }));
    await waitFor(() => expect(screen.queryByRole('group', { name: 'إحصاءات القائمة' })).toBeNull());
    expect(screen.getByRole('switch', { name: 'عرض الإحصاءات' })).not.toBeChecked();
  });

  it('no comparison shows when the list has no whole range to compare', async () => {
    const alone = Object.fromEntries(Object.entries(STATS).map(([key, figure]) => [key, { ...figure, previous: null, change: null }]));
    api([approved(1)], { stats: alone });
    open('/sales-invoices?filter[date_from]=2026-03-01&filter[branch_id]=');
    expect(await strip()).not.toHaveTextContent('عن الفترة السابقة');
  });

  it("opens on the shell's fiscal year and branch, written into the address, keeping the filters of a shared link", async () => {
    const { calls } = api([draft(1)]);
    const router = open('/sales-invoices?filter[status]=draft');
    await rowOf('عميل رقم 1');
    expect(decodeURIComponent(router.state.location.search)).toBe('?filter[status]=draft&filter[branch_id]=&filter[date_from]=2026-01-01&filter[date_to]=2026-12-31');
    expect(calls).toHaveLength(1);
  });

  it('a draft reads "مسودة" for its number and "—" for its open balance and base total; amounts carry their currency', async () => {
    api([draft(1), approved(2, { currency: { id: 3, code: 'JOD', decimal_places: 3 }, total: '250.5000', open_balance: '250.5000', base_total: '1277.5500' })]);
    open(MARCH);
    const cells = within(await rowOf('عميل رقم 1')).getAllByRole('cell');
    expect(cells[1]).toHaveTextContent('مسودة');
    expect(cells.filter((cell) => cell.textContent === '—')).toHaveLength(2);
    const foreign = await rowOf('SI-2026-00002');
    expect(foreign).toHaveTextContent('JOD 250.500');
    expect(foreign).toHaveTextContent('1,277.55');
    expect(within(foreign).getByText('SI-2026-00002').closest('[dir="ltr"]')).not.toBeNull();
    const headers = within(await table()).getAllByRole('columnheader').map((cell) => cell.textContent);
    expect(headers).toEqual(['', 'رقم الفاتورة', 'التاريخ', 'العميل', 'الحالة', 'الاستحقاق', 'الإجمالي', 'المدفوع', 'المتبقي', 'الإجمالي بعملة الأساس (ILS)', 'العملة', 'الفرع', 'إجراءات']);
  });

  it('the customer column sorts by the name the API knows', async () => {
    const { calls } = api([approved(1)]);
    open(MARCH);
    fireEvent.click(within(await table()).getByRole('button', { name: 'العميل' }));
    await waitFor(() => expect(calls.at(-1)).toContain('sort=partner_name'));
  });

  it('the row menu follows the state: a draft is edited or deleted, an approved invoice printed or returned, a cancelled one only printed', async () => {
    const { sent } = api([draft(1), approved(2), approved(3, { status: 'paid', open_balance: '0.0000' }), approved(4, { status: 'cancelled', open_balance: '0.0000' })]);
    files();
    const router = open(MARCH);
    const close = async () => {
      fireEvent.keyDown(screen.getByRole('menu'), { key: 'Escape' });
      await waitFor(() => expect(screen.queryByRole('menu')).toBeNull());
    };
    expect(menuItems(await openMenu(await rowOf('عميل رقم 1')))).toEqual(['تعديل', 'حذف']);
    await close();
    expect(menuItems(await openMenu(await rowOf('عميل رقم 3')))).toEqual(['طباعة', 'إنشاء مرتجع']);
    await close();
    expect(menuItems(await openMenu(await rowOf('عميل رقم 4')))).toEqual(['طباعة']);
    await close();
    fireEvent.click(within(await openMenu(await rowOf('عميل رقم 2'))).getByRole('menuitem', { name: 'طباعة' }));
    await waitFor(() => expect(sent).toEqual(['pdf 2 ?format=pdf']));
    await waitFor(() => expect(document.querySelector('iframe[data-print-frame]')).not.toBeNull());
    fireEvent.click(within(await openMenu(await rowOf('عميل رقم 2'))).getByRole('menuitem', { name: 'إنشاء مرتجع' }));
    await waitFor(() => expect(`${router.state.location.pathname}${router.state.location.search}`).toBe('/returns/new?invoice_id=2'));
    expect(await screen.findByRole('heading', { level: 1, name: 'مرتجعات المبيعات' })).toBeInTheDocument();
  });

  it.todo('PK-08: "تسجيل سند قبض" shows for vouchers.create on an approved or partly paid invoice and opens /receipt-vouchers/new?invoice_id=:id');

  it('a print the server refuses says its message', async () => {
    api([approved(1)]);
    server.use(http.get('*/api/v1/invoices/:id/export', () => HttpResponse.json({ message: 'محاولات كثيرة', code: 'too_many_requests' }, { status: 429 })));
    open(MARCH);
    fireEvent.click(within(await openMenu(await rowOf('عميل رقم 1'))).getByRole('menuitem', { name: 'طباعة' }));
    expect(await screen.findByText('محاولات كثيرة')).toBeInTheDocument();
  });

  it('a draft row opens S3-06 at its edit route, and its menu deletes it after asking, with the focus on the first row left', async () => {
    const { sent } = api([draft(1), draft(2)]);
    const router = open(MARCH);
    fireEvent.click(within(await openMenu(await rowOf('عميل رقم 2'))).getByRole('menuitem', { name: 'حذف' }));
    const dialog = await screen.findByRole('alertdialog');
    expect(dialog).toHaveTextContent('عميل رقم 2');
    expect(sent).toEqual([]);
    fireEvent.click(within(dialog).getByRole('button', { name: 'حذف' }));
    await waitFor(async () => expect(bodyRows(await table())).toHaveLength(1));
    expect(sent).toEqual(['delete 2']);
    await waitFor(async () => expect(await rowOf('عميل رقم 1')).toHaveFocus());
    fireEvent.click(await rowOf('عميل رقم 1'));
    await waitFor(() => expect(router.state.location.pathname).toBe('/sales-invoices/1/edit'));
  });

  it('a cancelled delete keeps its words while it closes and gives the focus back to its own row', async () => {
    api([draft(1), draft(2)]);
    open(MARCH);
    const cancel = slowQuestion();
    fireEvent.click(within(await openMenu(await rowOf('عميل رقم 2'))).getByRole('menuitem', { name: 'حذف' }));
    await cancel('عميل رقم 2');
    await waitFor(async () => expect(await rowOf('عميل رقم 2')).toHaveFocus());
  });

  it('delete drafts asks once, deletes each, and names the one refused with its message, the focus on the report', async () => {
    const { sent, state } = api([draft(1), draft(2), draft(3), approved(4)]);
    open(MARCH);
    for (const name of ['عميل رقم 1', 'عميل رقم 2', 'عميل رقم 3']) await tick(name);
    // Meanwhile another user approved the second and deleted the third.
    Object.assign(state.invoices[1]!, { status: 'approved', number: 'SI-2026-00002' });
    state.invoices.splice(2, 1);
    fireEvent.click(within(await bar()).getByRole('button', { name: 'حذف المسودات' }));
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'حذف المسودات' }));
    const report = await screen.findByText('تمّ 2، وتعذّر 1');
    expect(sent).toEqual(['delete 1', 'delete 2', 'delete 3']);
    expect(await bar()).toHaveTextContent('عميل رقم 2: الفاتورة ليست مسودة');
    await waitFor(async () => expect(bodyRows(await table())).toHaveLength(2));
    // The refused row is not a draft any more, so the button that asked is disabled: the focus is on the report.
    await waitFor(() => expect(report.closest('[role="status"]')).toHaveFocus());
  });

  it('the report of a bulk delete stays when the refused row leaves the filtered list', async () => {
    const { state } = api([draft(1)]);
    open(`${MARCH}&filter[status]=draft`);
    await tick('عميل رقم 1');
    Object.assign(state.invoices[0]!, { status: 'approved', number: 'SI-2026-00001' });
    fireEvent.click(within(await bar()).getByRole('button', { name: 'حذف المسودات' }));
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'حذف المسودات' }));
    expect(await screen.findByText('لا فواتير تطابق هذه التصفية')).toBeInTheDocument();
    expect(await bar()).toHaveTextContent('عميل رقم 1: الفاتورة ليست مسودة');
    await waitFor(() => expect(within(screen.getByRole('toolbar', { name: 'إجراءات على الصفوف المحددة' })).getByRole('status')).toHaveFocus());
    fireEvent.click(within(await bar()).getByRole('button', { name: 'إلغاء التحديد' }));
    await waitFor(() => expect(screen.queryByRole('toolbar', { name: 'إجراءات على الصفوف المحددة' })).toBeNull());
  });

  it('the report of a bulk delete stays, with the focus, when the last page empties', async () => {
    const { state } = api(Array.from({ length: 26 }, (_, n) => draft(n + 1)));
    open(`${MARCH}&filter[status]=draft`);
    await table();
    fireEvent.click(screen.getByRole('button', { name: 'الصفحة التالية' }));
    await waitFor(async () => expect(await rowOf('عميل رقم 26')).toBeInTheDocument());
    await tick('عميل رقم 26');
    Object.assign(state.invoices[25]!, { status: 'approved', number: 'SI-2026-00026' });
    fireEvent.click(within(await bar()).getByRole('button', { name: 'حذف المسودات' }));
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'حذف المسودات' }));
    await waitFor(async () => expect(await rowOf('عميل رقم 25')).toBeInTheDocument());
    expect(await bar()).toHaveTextContent('عميل رقم 26: الفاتورة ليست مسودة');
    await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
    expect(document.body).not.toHaveFocus();
  });

  it('a bulk delete the server stops for too many requests asks for no more, and reports the drafts left', async () => {
    const { sent, state } = api([draft(1), draft(2), draft(3)]);
    open(MARCH);
    for (const name of ['عميل رقم 1', 'عميل رقم 2', 'عميل رقم 3']) await tick(name);
    let asked = 0;
    server.use(http.delete('*/api/v1/invoices/:id', () => (++asked === 2 ? HttpResponse.json({ message: 'محاولات كثيرة', code: 'too_many_requests' }, { status: 429 }) : undefined)));
    fireEvent.click(within(await bar()).getByRole('button', { name: 'حذف المسودات' }));
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'حذف المسودات' }));
    expect(await screen.findByText('تمّ 1، وتعذّر 2')).toBeInTheDocument();
    expect(sent).toEqual(['delete 1']);
    expect(asked).toBe(2);
    expect(state.invoices).toHaveLength(2);
    expect(await bar()).toHaveTextContent('2 محددة');
  });

  it('prints and exports the ticked rows, and a print refused as a whole says its message once', async () => {
    const { sent } = api([approved(1), approved(2), draft(3)]);
    const saved = files();
    open(MARCH);
    await tick('عميل رقم 1');
    await tick('عميل رقم 3');
    fireEvent.click(within(await bar()).getByRole('button', { name: 'تصدير' }));
    await waitFor(() => expect(saved).toEqual(['invoices.xlsx']));
    expect(sent).toEqual(['export ?format=xlsx&filter[type]=sales&filter[ids][]=1&filter[ids][]=3']);
    await waitFor(() => expect(screen.queryByRole('toolbar', { name: 'إجراءات على الصفوف المحددة' })).toBeNull());
    await tick('عميل رقم 1');
    await tick('عميل رقم 3');
    fireEvent.click(within(await bar()).getByRole('button', { name: 'طباعة' }));
    await waitFor(() => expect(sent.at(-1)).toBe('print ?filter[ids][]=1&filter[ids][]=3'));
    await waitFor(() => expect(screen.queryByRole('toolbar', { name: 'إجراءات على الصفوف المحددة' })).toBeNull());

    const refused = 'لا يمكن طباعة أكثر من 50 فاتورة في ملف واحد.';
    server.use(http.get('*/api/v1/invoices/print', () => HttpResponse.json({ message: 'بيانات غير صالحة', code: 'validation_failed', errors: { 'filter.ids': [refused] } }, { status: 422 })));
    await tick('عميل رقم 1');
    await tick('عميل رقم 3');
    fireEvent.click(within(await bar()).getByRole('button', { name: 'طباعة' }));
    await waitFor(async () => expect(within(await bar()).getAllByText(refused)).toHaveLength(1));
    // The rows stay ticked, to untick some and try again.
    expect(await bar()).toHaveTextContent('2 محددة');
  });

  it('exports the list with the current filters', async () => {
    const { sent } = api([approved(1)]);
    const saved = files();
    open(`${MARCH}&filter[status]=approved`);
    await table();
    fireEvent.click(screen.getByRole('button', { name: 'تصدير' }));
    await waitFor(() => expect(saved).toEqual(['invoices.xlsx']));
    expect(sent).toEqual(['export ?format=xlsx&filter[type]=sales&filter[date_from]=2026-03-01&filter[date_to]=2026-03-31&filter[status]=approved']);
  });

  it('the figure "المتأخر" sets "المتأخرة فقط"', async () => {
    const { calls } = api([approved(1, { is_overdue: true }), approved(2)]);
    open(MARCH);
    fireEvent.click(within(await strip()).getByRole('button', { name: 'المتأخر' }));
    await waitFor(async () => expect(bodyRows(await table())).toHaveLength(1));
    expect(calls.at(-1)).toContain('filter[overdue]=1');
    expect(screen.getByRole('switch', { name: 'المتأخرة فقط' })).toBeChecked();
  });

  it('the figure "المتأخر" leaves the state filter, which it does not follow: the list shows what it counts', async () => {
    const { calls } = api([approved(1, { is_overdue: true }), draft(2)]);
    const router = open(`${MARCH}&filter[status]=draft`);
    fireEvent.click(within(await strip()).getByRole('button', { name: 'المتأخر' }));
    await waitFor(async () => expect(await rowOf('SI-2026-00001')).toBeInTheDocument());
    expect(calls.at(-1)).not.toContain('filter[status]');
    expect(router.state.location.search).not.toContain('status');
  });

  it('a type in the address never changes what the file holds', async () => {
    const { sent } = api([approved(1)]);
    files();
    open(`${MARCH}&filter[type]=purchase`);
    await table();
    fireEvent.click(screen.getByRole('button', { name: 'تصدير' }));
    await waitFor(() => expect(sent).toEqual(['export ?format=xlsx&filter[type]=sales&filter[date_from]=2026-03-01&filter[date_to]=2026-03-31']));
  });

  it('a second print asked while the first is being built says to wait', async () => {
    const { sent } = api([approved(1), approved(2)]);
    files();
    let answer = () => {};
    server.use(http.get('*/api/v1/invoices/:id/export', async () => (await new Promise<void>((done) => (answer = done)), undefined)));
    open(MARCH);
    fireEvent.click(within(await openMenu(await rowOf('عميل رقم 1'))).getByRole('menuitem', { name: 'طباعة' }));
    await waitFor(() => expect(screen.queryByRole('menu')).toBeNull());
    fireEvent.click(within(await openMenu(await rowOf('عميل رقم 2'))).getByRole('menuitem', { name: 'طباعة' }));
    expect(await screen.findByText('انتظر حتى تجهز الفاتورة السابقة')).toBeInTheDocument();
    answer();
    await waitFor(() => expect(sent).toEqual(['pdf 1 ?format=pdf']));
  });

  it('a range the server refuses says so beside its dates', async () => {
    api([approved(1)]);
    const message = 'تاريخ النهاية قبل تاريخ البداية';
    server.use(http.get('*/api/v1/invoices', () => HttpResponse.json({ message: 'بيانات غير صالحة', code: 'validation_failed', errors: { 'filter.date_to': [message] } }, { status: 422 })));
    open('/sales-invoices?filter[date_from]=2026-03-31&filter[date_to]=2026-03-01&filter[branch_id]=');
    expect((await screen.findAllByText(message)).length).toBeGreaterThan(0);
    expect(screen.getByText('صحّح التصفية أعلاه لعرض القائمة')).toBeInTheDocument();
  });

  it('an empty range says so and offers "فاتورة مبيعات جديدة" and "مسح التصفية"; a search with no match only the second', async () => {
    api([]);
    const router = open(MARCH);
    expect(await screen.findByText('لا فواتير مبيعات في هذه الفترة')).toBeInTheDocument();
    expect(screen.getAllByRole('link', { name: 'فاتورة مبيعات جديدة' })).toHaveLength(2);
    await router.navigate(`${MARCH}&search=xyz`);
    expect(await screen.findByText('لا فواتير تطابق هذه التصفية')).toBeInTheDocument();
    expect(screen.getAllByRole('link', { name: 'فاتورة مبيعات جديدة' })).toHaveLength(1);
    fireEvent.click(screen.getAllByRole('button', { name: 'مسح التصفية' }).at(-1)!);
    await waitFor(() => expect(decodeURIComponent(router.state.location.search)).toBe('?filter[branch_id]=&filter[date_from]=2026-01-01&filter[date_to]=2026-12-31'));
  });

  it('a list that fails to load offers a retry', async () => {
    api([approved(1)]);
    let failing = true;
    server.use(http.get('*/api/v1/invoices', () => (failing ? HttpResponse.json({ message: 'خطأ في الخادم' }, { status: 500 }) : undefined)));
    open(MARCH);
    const retry = await screen.findByRole('button', { name: 'إعادة المحاولة' });
    failing = false;
    fireEvent.click(retry);
    expect(await rowOf('SI-2026-00001')).toBeInTheDocument();
  });

  it('a read-only company sees no "فاتورة مبيعات جديدة", no change in the row menu and no "حذف المسودات"', async () => {
    api([approved(1), draft(2)], { me: meAnswers.read_only });
    open(MARCH);
    expect(menuItems(await openMenu(await rowOf('SI-2026-00001')))).toEqual(['طباعة']);
    fireEvent.keyDown(screen.getByRole('menu'), { key: 'Escape' });
    expect(screen.queryByRole('link', { name: 'فاتورة مبيعات جديدة' })).toBeNull();
    await tick('عميل رقم 2');
    expect(within(await bar()).queryByRole('button', { name: 'حذف المسودات' })).toBeNull();
  });

  it('a user without invoices.view gets the 403 page', async () => {
    const me = structuredClone(meAnswers.owner);
    me.data.abilities = me.data.abilities.filter((ability) => ability !== 'invoices.view');
    const { calls } = api([approved(1)], { me });
    open();
    expect(await screen.findByRole('heading', { name: /لا تملك صلاحية/ })).toBeInTheDocument();
    expect(calls).toEqual([]);
  });

  it('the keyboard: / focuses the search, Up and Down move, Space ticks, Enter opens, n opens "فاتورة مبيعات جديدة"', async () => {
    api([approved(1), approved(2)]);
    const router = open(MARCH);
    const first = await rowOf('SI-2026-00001');
    fireEvent.keyDown(document.body, { key: '/' });
    expect(screen.getByRole('searchbox')).toHaveFocus();
    fireEvent.keyDown(screen.getByRole('searchbox'), { key: 'n', code: 'KeyN' });
    expect(router.state.location.pathname).toBe('/sales-invoices');
    first.focus();
    fireEvent.keyDown(first, { key: 'ArrowDown' });
    const second = await rowOf('SI-2026-00002');
    expect(second).toHaveFocus();
    fireEvent.keyDown(second, { key: ' ' });
    expect(within(second).getByRole('checkbox')).toBeChecked();
    fireEvent.keyDown(second, { key: 'Enter' });
    await waitFor(() => expect(router.state.location.pathname).toBe('/invoices/2'));
    await router.navigate(MARCH);
    await rowOf('SI-2026-00001');
    fireEvent.keyDown(document.body, { key: 'ى', code: 'KeyN' });
    await waitFor(() => expect(router.state.location.pathname).toBe('/sales-invoices/new'));
  });

  it('on a phone each invoice is a card: number (or "مسودة"), customer, date, total and the status badge', async () => {
    api([approved(1, { is_overdue: true }), draft(2)]);
    open(MARCH);
    await table();
    const [first, second] = within(screen.getByRole('list', { name: 'فواتير المبيعات' })).getAllByRole('listitem');
    for (const text of ['SI-2026-00001', 'عميل رقم 1', '05/03/2026', 'ILS 1,160.00', 'معتمدة', 'متأخرة']) expect(first).toHaveTextContent(text);
    for (const text of ['مسودة', 'عميل رقم 2', '05/03/2026', 'ILS 1,160.00']) expect(second).toHaveTextContent(text);
  });
});

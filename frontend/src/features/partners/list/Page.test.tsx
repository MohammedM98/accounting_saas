import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeAll, beforeEach, describe, expect, it } from 'vitest';
import { range } from '@/test/range';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { slowQuestion } from '@/test/closing';
import { meAnswers } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S3-01 Parties list (docs/screens/S3.md, PK-06-P4-01) on the API of PK-06-P3-03 and P3-04 mocked as it
// answers: `GET /api/v1/partners?include=balance` pages, sorts and filters on the server and gives each
// row's balances with their side and `meta.stats` (each figure {value, previous, change}, the last two
// null: as of today); `POST …/deactivate`, `…/activate`; `DELETE` answers 409 `has_history` for a party
// something points at; `GET …/export?format=xlsx` takes the same filters, or `filter[ids][]` of the ticked
// rows. The screen calculates nothing: every balance, side, count and total is the API's.

// Radix Select asks the browser for these; jsdom has none.
beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});
// The switch "عرض الإحصاءات" is kept in the browser: each case starts with it on.
beforeEach(() => localStorage.clear());

type Partner = {
  id: number;
  code: string;
  name: string;
  is_customer: boolean;
  is_supplier: boolean;
  tax_number: string | null;
  phone: string | null;
  email: string | null;
  currency: { id: number; code: string } | null;
  receivable_account: { id: number; code: string; name_ar: string } | null;
  payable_account: { id: number; code: string; name_ar: string } | null;
  credit_limit: string | null;
  payment_terms_days: number | null;
  is_active: boolean;
  receivable_balance: string | null;
  receivable_side: 'debit' | 'credit' | null;
  payable_balance: string | null;
  payable_side: 'debit' | 'credit' | null;
  over_limit: boolean;
};

const RECEIVABLES = { id: 11, code: '1130', name_ar: 'الذمم المدينة' };
const PAYABLES = { id: 21, code: '2110', name_ar: 'الذمم الدائنة' };

const customer = (id: number, extra: Partial<Partner> = {}): Partner => ({
  id,
  code: `C${String(id).padStart(3, '0')}`,
  name: `عميل رقم ${id}`,
  is_customer: true,
  is_supplier: false,
  tax_number: null,
  phone: '0599123456',
  email: null,
  currency: null,
  receivable_account: RECEIVABLES,
  payable_account: null,
  credit_limit: null,
  payment_terms_days: 30,
  is_active: true,
  receivable_balance: '0.0000',
  receivable_side: null,
  payable_balance: null,
  payable_side: null,
  over_limit: false,
  ...extra,
});

const supplier = (id: number, extra: Partial<Partner> = {}): Partner =>
  customer(id, {
    code: `S${String(id).padStart(3, '0')}`,
    name: `مورد رقم ${id}`,
    is_customer: false,
    is_supplier: true,
    receivable_account: null,
    payable_account: PAYABLES,
    receivable_balance: null,
    payable_balance: '0.0000',
    ...extra,
  });

type Figure = { value: string | number; previous: null; change: null };
const figure = (value: string | number): Figure => ({ value, previous: null, change: null });
const STATS = { active_count: figure(40), receivables_total: figure('18250.5000'), payables_total: figure('0.0000'), over_limit_count: figure(0) };

function api(partners: Partner[], { me = meAnswers.owner, stats = STATS }: { me?: typeof meAnswers.owner; stats?: typeof STATS } = {}) {
  const state = { partners: partners.map((p) => ({ ...p })) };
  const calls: string[] = [];
  const sent: string[] = [];
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json(me)),
    http.get('*/api/v1/currencies', () =>
      HttpResponse.json({ data: [{ id: 1, code: 'ILS', name_ar: 'شيكل' }, { id: 2, code: 'USD', name_ar: 'دولار أمريكي' }], meta: { page: 1, per_page: 100, total: 2 } }),
    ),
    http.get('*/api/v1/partners/export', ({ request }) => {
      sent.push(`export ${decodeURIComponent(new URL(request.url).search)}`);
      return new HttpResponse('xlsx', { headers: { 'Content-Type': 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition': 'attachment; filename="partners.xlsx"' } });
    }),
    http.get('*/api/v1/partners', ({ request }) => {
      const url = new URL(request.url);
      calls.push(decodeURIComponent(url.search));
      const q = url.searchParams;
      let rows = state.partners;
      if (q.get('filter[kind]') === 'customer') rows = rows.filter((p) => p.is_customer);
      if (q.get('filter[kind]') === 'supplier') rows = rows.filter((p) => p.is_supplier);
      if (q.get('filter[is_active]')) rows = rows.filter((p) => p.is_active === (q.get('filter[is_active]') === '1'));
      if (q.get('filter[over_limit]') === '1') rows = rows.filter((p) => p.over_limit);
      const n = Number(q.get('page') ?? '1');
      const per = Number(q.get('per_page') ?? '25');
      return HttpResponse.json({
        data: rows.slice((n - 1) * per, n * per),
        meta: { page: n, per_page: per, total: rows.length, currency_code: 'ILS', ...(q.get('include') === 'balance' && { stats }) },
      });
    }),
    http.post('*/api/v1/partners/:id/:action', ({ params }) => {
      sent.push(`${String(params.action)} ${String(params.id)}`);
      const row = state.partners.find((p) => String(p.id) === params.id)!;
      row.is_active = params.action === 'activate';
      return HttpResponse.json({ data: row });
    }),
    http.delete('*/api/v1/partners/:id', ({ params }) => {
      sent.push(`delete ${String(params.id)}`);
      const row = state.partners.find((p) => String(p.id) === params.id)!;
      if (row.name.includes('فاتورة')) return HttpResponse.json({ message: 'لا يمكن حذف سجل له حركات', code: 'has_history' }, { status: 409 });
      state.partners = state.partners.filter((p) => p !== row);
      return HttpResponse.json({ data: { id: row.id, deleted: true } });
    }),
  );
  return { state, calls, sent };
}

function open(path = '/partners?kind=customer') {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

const table = (name = 'العملاء') => screen.findByRole('table', { name });
const bodyRows = (t: HTMLElement) => within(t).getAllByRole('row').filter((row) => row.closest('tbody'));
const rowOf = async (text: string, name?: string) => bodyRows(await table(name)).find((row) => row.textContent?.includes(text))!;
const headers = (t: HTMLElement) => within(t).getAllByRole('columnheader').map((cell) => cell.textContent ?? '');
const strip = () => screen.findByRole('group', { name: 'إحصاءات القائمة' });
const openMenu = (row: HTMLElement) => {
  const trigger = within(row).getByRole('button', { name: /^إجراءات/ });
  fireEvent.pointerDown(trigger, { button: 0, ctrlKey: false });
  return screen.findByRole('menu');
};

describe('S3-01 Parties list', () => {
  it('Given 40 customers, when /partners?kind=customer opens, then 25 rows show, the supplier columns are hidden, and the strip shows the active count and the receivables total from meta.stats', async () => {
    const { calls } = api(Array.from({ length: 40 }, (_, i) => customer(i + 1)));
    open();
    const t = await table();
    expect(bodyRows(t)).toHaveLength(25);
    expect(screen.getByText(range('1–25', '40'))).toBeInTheDocument();
    expect(screen.getByRole('heading', { name: 'العملاء' })).toBeInTheDocument();
    expect(screen.getAllByRole('link', { name: 'عميل جديد' })[0]).toHaveAttribute('href', '/partners/new?kind=customer');
    const shown = headers(t);
    expect(shown.some((h) => h.startsWith('رصيد العميل'))).toBe(true);
    expect(shown.some((h) => h.startsWith('رصيد المورد') || h.startsWith('جهة رصيد المورد'))).toBe(false);
    // The list asks for the balances and the strip, of customers, active ones first (part 6).
    expect(calls[0]).toBe('?page=1&per_page=25&sort=name&filter[is_active]=1&include=balance&filter[kind]=customer');
    const figures = await strip();
    expect(within(figures).getByText('عدد العملاء النشطين').closest('div')).toHaveTextContent('40');
    expect(within(figures).getByText('ذمم العملاء').closest('div')).toHaveTextContent('18,250.50');
    expect(within(figures).queryByText('ذمم الموردين')).toBeNull();
    // As of today: no comparison.
    expect(within(figures).queryByText('عن الفترة السابقة')).toBeNull();
  });

  it('Given a customer with an approved invoice, when the accountant deletes it, then it is refused with has_history and the row stays', async () => {
    const { sent } = api([customer(1, { name: 'عميل له فاتورة' }), customer(2)], { me: meAnswers.accountant });
    open();
    const menu = await openMenu(await rowOf('عميل له فاتورة'));
    fireEvent.click(within(menu).getByRole('menuitem', { name: 'حذف' }));
    const dialog = await screen.findByRole('alertdialog');
    expect(sent).toEqual([]);
    fireEvent.click(within(dialog).getByRole('button', { name: 'حذف' }));
    expect(await within(dialog).findByText('لا يمكن حذف سجل له حركات')).toBeInTheDocument();
    expect(sent).toEqual(['delete 1']);
    fireEvent.keyDown(dialog, { key: 'Escape' });
    expect(await rowOf('عميل له فاتورة')).toBeInTheDocument();
    expect(bodyRows(await table())).toHaveLength(2);
  });

  it('Given a data-entry user, when the list opens, then there is no "عميل جديد" and no row menu change', async () => {
    api([customer(1)], { me: meAnswers.data_entry });
    const router = open();
    const row = await rowOf('عميل رقم 1');
    expect(screen.queryByRole('link', { name: 'عميل جديد' })).toBeNull();
    expect(within(row).queryByRole('button', { name: /^إجراءات/ })).toBeNull();
    // The export stays (part 4, read-only).
    expect(screen.getByRole('button', { name: 'تصدير' })).toBeInTheDocument();
    // Until S3-18 exists the row opens nothing for a user without partners.manage.
    fireEvent.click(row);
    expect(router.state.location.pathname).toBe('/partners');
  });

  it.todo("PK-08: Given a data-entry user, when a row is clicked, then the statement S3-18 opens with the party and the shell's year");

  it('Given a customer with a credit limit of 5,000.00 and a balance of 6,200.00, when the filter "تجاوز حد الائتمان" is set, then the customer shows with the badge "تجاوز الحد"', async () => {
    const { calls } = api([
      customer(1, { name: 'عميل متجاوز', credit_limit: '5000.0000', receivable_balance: '6200.0000', receivable_side: 'debit', over_limit: true }),
      customer(2, { name: 'عميل ضمن الحد', credit_limit: '5000.0000', receivable_balance: '1200.0000', receivable_side: 'debit' }),
    ]);
    open();
    expect(bodyRows(await table())).toHaveLength(2);
    fireEvent.click(screen.getAllByRole('switch', { name: 'تجاوز حد الائتمان' })[0]!);
    await waitFor(() => expect(bodyRows(screen.getByRole('table', { name: 'العملاء' }))).toHaveLength(1));
    expect(calls.at(-1)).toContain('filter[over_limit]=1');
    const row = await rowOf('عميل متجاوز');
    expect(row).toHaveTextContent('تجاوز الحد');
    expect(row).toHaveTextContent('6,200.00');
    expect(row).toHaveTextContent('5,000.00');
    expect(row).toHaveTextContent('مدين');
  });

  it("the kind in the URL hides the other kind's columns", async () => {
    api([customer(1), supplier(2, { payable_balance: '730.0000', payable_side: 'credit' })], {
      stats: { ...STATS, payables_total: figure('730.0000') },
    });
    const router = open('/partners?kind=supplier');
    let t = await table('الموردون');
    let shown = headers(t);
    expect(screen.getByRole('heading', { name: 'الموردون' })).toBeInTheDocument();
    expect(screen.getAllByRole('link', { name: 'مورد جديد' })[0]).toHaveAttribute('href', '/partners/new?kind=supplier');
    expect(shown.some((h) => h.startsWith('رصيد المورد'))).toBe(true);
    for (const hidden of ['رصيد العميل', 'جهة رصيد العميل', 'حد الائتمان', 'تجاوز الحد']) expect(shown.some((h) => h.startsWith(hidden))).toBe(false);
    expect(within(await rowOf('مورد رقم 2', 'الموردون')).getByText('730.00')).toBeInTheDocument();
    const figures = await strip();
    expect(within(figures).getByText('ذمم الموردين')).toBeInTheDocument();
    expect(within(figures).queryByText('ذمم العملاء')).toBeNull();
    // Without a kind both kinds' columns show, and the main button is "جديد".
    await router.navigate('/partners');
    t = await table('العملاء والموردون');
    shown = headers(t);
    expect(shown.some((h) => h.startsWith('رصيد العميل'))).toBe(true);
    expect(shown.some((h) => h.startsWith('رصيد المورد'))).toBe(true);
    expect(screen.getAllByRole('link', { name: 'جديد' })[0]).toHaveAttribute('href', '/partners/new');
  });

  it('no balance is calculated in the browser', async () => {
    // Two rows whose balances add up to 300; the strip shows the server's 999.00, never a sum of its own.
    api([customer(1, { receivable_balance: '100.0000', receivable_side: 'debit' }), customer(2, { receivable_balance: '200.0000', receivable_side: 'credit' })], {
      stats: { ...STATS, receivables_total: figure('999.0000'), active_count: figure(7) },
    });
    open();
    const figures = await strip();
    expect(within(figures).getByText('ذمم العملاء').closest('div')).toHaveTextContent('999.00');
    expect(within(figures).getByText('عدد العملاء النشطين').closest('div')).toHaveTextContent('7');
    expect(figures).not.toHaveTextContent('300.00');
    // Each side is the API's word, shown as it is: a credit balance stays 200.00 دائن, never -200.00.
    const second = await rowOf('عميل رقم 2');
    expect(second).toHaveTextContent('200.00');
    expect(second).toHaveTextContent('دائن');
    expect(second).not.toHaveTextContent('-200');
    // No table footer adds up a column.
    expect(within(await table()).queryByRole('rowgroup', { name: /المجموع/ })).toBeNull();
  });

  it('the columns show what the API gives: code and phone left to right, the kind badges, the base currency and "بلا حد" when empty', async () => {
    api([customer(1, { is_supplier: true, payable_account: PAYABLES, payable_balance: '0.0000', tax_number: '562871234' }), customer(2, { currency: { id: 2, code: 'USD' }, credit_limit: '5000.0000' })]);
    open('/partners');
    const first = await rowOf('عميل رقم 1', 'العملاء والموردون');
    expect(within(first).getByText('C001').closest('[dir="ltr"]')).not.toBeNull();
    expect(within(first).getByText('0599123456').closest('[dir="ltr"]')).not.toBeNull();
    expect(within(first).getByText('عميل')).toBeInTheDocument();
    expect(within(first).getByText('مورد')).toBeInTheDocument();
    expect(first).toHaveTextContent('562871234');
    expect(first).toHaveTextContent('عملة الأساس');
    expect(first).toHaveTextContent('بلا حد');
    expect(first).toHaveTextContent('نشط');
    const second = await rowOf('عميل رقم 2', 'العملاء والموردون');
    expect(second).toHaveTextContent('USD');
    expect(second).toHaveTextContent('5,000.00');
  });

  it('opens on the active parties, and "الكل" keeps the inactive ones in the list', async () => {
    const { calls } = api([customer(1), customer(2, { is_active: false, name: 'عميل معطل' })]);
    const router = open();
    expect(bodyRows(await table())).toHaveLength(1);
    expect(decodeURIComponent(router.state.location.search)).toBe('?kind=customer&filter[is_active]=1');
    fireEvent.click(screen.getAllByRole('combobox', { name: 'الحالة' })[0]!);
    fireEvent.click(await screen.findByRole('option', { name: 'الكل' }));
    await waitFor(() => expect(bodyRows(screen.getByRole('table', { name: 'العملاء' }))).toHaveLength(2));
    // "الكل" stays in the address as an empty value and asks the server for every status.
    expect(decodeURIComponent(router.state.location.search)).toBe('?kind=customer&filter[is_active]=');
    expect(calls.at(-1)).not.toContain('filter[is_active]');
    expect(await rowOf('عميل معطل')).toHaveTextContent('معطَّل');
  });

  it('a row opens S3-02 for partners.manage, and its menu edits it', async () => {
    api([customer(1)]);
    server.use(http.get('*/api/v1/partners/1', () => HttpResponse.json({ data: { ...customer(1), address: null, notes: null, has_postings: false } })));
    const router = open();
    const menu = await openMenu(await rowOf('عميل رقم 1'));
    expect(within(menu).getAllByRole('menuitem').map((item) => item.textContent)).toEqual(['تعديل', 'تعطيل', 'حذف']);
    fireEvent.click(within(menu).getByRole('menuitem', { name: 'تعديل' }));
    await waitFor(() => expect(router.state.location.pathname).toBe('/partners/1/edit'));
    await router.navigate('/partners?kind=customer');
    fireEvent.click(await rowOf('عميل رقم 1'));
    await waitFor(() => expect(router.state.location.pathname).toBe('/partners/1/edit'));
  });

  it('switching off asks first and adds the line about receipts when the balance is not zero', async () => {
    const { sent } = api([customer(1, { name: 'عميل عليه رصيد', receivable_balance: '450.0000', receivable_side: 'debit' }), customer(2, { name: 'عميل بلا رصيد' })]);
    open('/partners?kind=customer&filter[is_active]=');
    let menu = await openMenu(await rowOf('عميل بلا رصيد'));
    fireEvent.click(within(menu).getByRole('menuitem', { name: 'تعطيل' }));
    let dialog = await screen.findByRole('alertdialog');
    expect(dialog).toHaveTextContent('لن يظهر في الفواتير والسندات الجديدة، ويبقى رصيده وحركاته');
    expect(dialog).not.toHaveTextContent('لا يمكن تسجيل قبض أو صرف له حتى يُفعَّل');
    fireEvent.click(within(dialog).getByRole('button', { name: 'إلغاء' }));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
    menu = await openMenu(await rowOf('عميل عليه رصيد'));
    fireEvent.click(within(menu).getByRole('menuitem', { name: 'تعطيل' }));
    dialog = await screen.findByRole('alertdialog');
    expect(dialog).toHaveTextContent('لا يمكن تسجيل قبض أو صرف له حتى يُفعَّل');
    expect(sent).toEqual([]);
    fireEvent.click(within(dialog).getByRole('button', { name: 'تعطيل' }));
    await waitFor(() => expect(sent).toEqual(['deactivate 1']));
    await waitFor(async () => expect(await rowOf('عميل عليه رصيد')).toHaveTextContent('معطَّل'));
  });

  it('a cancelled question keeps its words while it closes and gives the focus back to its own row', async () => {
    api([customer(1), customer(2)]);
    open();
    const cancel = slowQuestion();
    for (const item of ['تعطيل', 'حذف']) {
      fireEvent.click(within(await openMenu(await rowOf('عميل رقم 2'))).getByRole('menuitem', { name: item }));
      await cancel('عميل رقم 2');
      await waitFor(async () => expect(await rowOf('عميل رقم 2')).toHaveFocus());
    }
  });

  it('after a delete the row leaves and the focus goes to the first row left', async () => {
    api([customer(1), customer(2), customer(3)]);
    open();
    fireEvent.click(within(await openMenu(await rowOf('عميل رقم 2'))).getByRole('menuitem', { name: 'حذف' }));
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'حذف' }));
    await waitFor(async () => expect(bodyRows(await table())).toHaveLength(2));
    await waitFor(async () => expect(await rowOf('عميل رقم 1')).toHaveFocus());
  });

  it('switching on does not ask', async () => {
    const { sent } = api([customer(1, { is_active: false })]);
    open('/partners?kind=customer&filter[is_active]=');
    const menu = await openMenu(await rowOf('عميل رقم 1'));
    fireEvent.click(within(menu).getByRole('menuitem', { name: 'تفعيل' }));
    await waitFor(() => expect(sent).toEqual(['activate 1']));
    expect(screen.queryByRole('alertdialog')).toBeNull();
    await waitFor(async () => expect(await rowOf('عميل رقم 1')).toHaveTextContent('نشط'));
  });

  it('a read-only company sees no "عميل جديد" and no row menu, and keeps the export', async () => {
    api([customer(1)], { me: meAnswers.read_only });
    open();
    const row = await rowOf('عميل رقم 1');
    expect(screen.queryByRole('link', { name: 'عميل جديد' })).toBeNull();
    expect(within(row).queryByRole('button', { name: /^إجراءات/ })).toBeNull();
    expect(screen.getByRole('button', { name: 'تصدير' })).toBeInTheDocument();
  });

  it('exports the list with the current filters and the kind', async () => {
    const { sent } = api([customer(1)]);
    const clicked: string[] = [];
    const click = HTMLAnchorElement.prototype.click;
    HTMLAnchorElement.prototype.click = function (this: HTMLAnchorElement) {
      clicked.push(this.download);
    };
    URL.createObjectURL ??= () => 'blob:partners';
    URL.revokeObjectURL ??= () => {};
    try {
      open('/partners?kind=customer&filter[is_active]=1&search=نور');
      await table();
      fireEvent.click(screen.getByRole('button', { name: 'تصدير' }));
      await waitFor(() => expect(clicked).toEqual(['partners.xlsx']));
      expect(sent).toEqual(['export ?format=xlsx&filter[is_active]=1&search=نور&filter[kind]=customer']);
    } finally {
      HTMLAnchorElement.prototype.click = click;
    }
  });

  it('the bulk bar has "تصدير" only, and exports the ticked rows', async () => {
    const { sent } = api([customer(1), customer(2), customer(3)]);
    const click = HTMLAnchorElement.prototype.click;
    HTMLAnchorElement.prototype.click = () => {};
    URL.createObjectURL ??= () => 'blob:partners';
    URL.revokeObjectURL ??= () => {};
    try {
      open();
      await table();
      fireEvent.click(within(await rowOf('عميل رقم 1')).getByRole('checkbox'));
      fireEvent.click(within(await rowOf('عميل رقم 3')).getByRole('checkbox'));
      const bar = await screen.findByRole('toolbar', { name: /التحديد|المحدد/ });
      expect(within(bar).queryByRole('button', { name: /طباعة|حذف/ })).toBeNull();
      fireEvent.click(within(bar).getByRole('button', { name: 'تصدير' }));
      await waitFor(() => expect(sent).toEqual(['export ?format=xlsx&filter[ids][]=1&filter[ids][]=3']));
    } finally {
      HTMLAnchorElement.prototype.click = click;
    }
  });

  it('the switch "عرض الإحصاءات" hides the strip and is remembered', async () => {
    api([customer(1)]);
    open();
    await strip();
    fireEvent.click(screen.getByRole('switch', { name: 'عرض الإحصاءات' }));
    await waitFor(() => expect(screen.queryByRole('group', { name: 'إحصاءات القائمة' })).toBeNull());
    expect(screen.getByRole('switch', { name: 'عرض الإحصاءات' })).not.toBeChecked();
  });

  it('the switch stays off when the list is opened again', async () => {
    api([customer(1)]);
    open();
    await strip();
    fireEvent.click(screen.getByRole('switch', { name: 'عرض الإحصاءات' }));
    await waitFor(() => expect(screen.queryByRole('group', { name: 'إحصاءات القائمة' })).toBeNull());
    // A second visit of the same user, in the same browser.
    cleanup();
    open();
    await table();
    expect(screen.getByRole('switch', { name: 'عرض الإحصاءات' })).not.toBeChecked();
    expect(screen.queryByRole('group', { name: 'إحصاءات القائمة' })).toBeNull();
  });

  it('the figure "تجاوزوا حد الائتمان" sets the filter when chosen', async () => {
    const { calls } = api([customer(1, { over_limit: true, name: 'عميل متجاوز' }), customer(2)], { stats: { ...STATS, over_limit_count: figure(1) } });
    open();
    const figures = await strip();
    fireEvent.click(within(figures).getByRole('button', { name: /تجاوزوا حد الائتمان/ }));
    await waitFor(() => expect(calls.at(-1)).toContain('filter[over_limit]=1'));
    await waitFor(() => expect(bodyRows(screen.getByRole('table', { name: 'العملاء' }))).toHaveLength(1));
  });

  it('the credit-limit filter does not follow to the suppliers, where it has no field', async () => {
    const { calls, sent } = api([customer(1, { over_limit: true, is_supplier: true, payable_account: PAYABLES, payable_balance: '0.0000' }), supplier(2)]);
    const click = HTMLAnchorElement.prototype.click;
    HTMLAnchorElement.prototype.click = () => {};
    URL.createObjectURL ??= () => 'blob:partners';
    URL.revokeObjectURL ??= () => {};
    try {
      const router = open('/partners?kind=customer&filter[is_active]=1&filter[over_limit]=1');
      await table();
      fireEvent.click(screen.getAllByRole('combobox', { name: 'النوع' })[0]!);
      fireEvent.click(await screen.findByRole('option', { name: 'الموردون' }));
      await waitFor(() => expect(bodyRows(screen.getByRole('table', { name: 'الموردون' }))).toHaveLength(2));
      expect(decodeURIComponent(router.state.location.search)).toBe('?kind=supplier&filter[is_active]=1');
      expect(calls.at(-1)).not.toContain('over_limit');
      fireEvent.click(screen.getByRole('button', { name: 'تصدير' }));
      await waitFor(() => expect(sent).toEqual(['export ?format=xlsx&filter[is_active]=1&filter[kind]=supplier']));
    } finally {
      HTMLAnchorElement.prototype.click = click;
    }
  });

  it('the kind names the page: "مسح التصفية" keeps it, and it is not counted as a filter', async () => {
    api([customer(1)]);
    const router = open('/partners?kind=customer&filter[is_active]=1');
    await table();
    // The phone's filter button counts the status only, never the kind.
    expect(screen.getByRole('button', { name: 'تصفية (1)' })).toBeInTheDocument();
    await router.navigate('/partners?kind=customer&filter[is_active]=1&filter[over_limit]=1');
    fireEvent.click((await screen.findAllByRole('button', { name: 'مسح التصفية' }))[0]!);
    await waitFor(() => expect(router.state.location.search).toContain('kind=customer'));
    expect(router.state.location.search).not.toContain('over_limit');
    expect(await table()).toBeInTheDocument();
  });

  it('an empty list offers the first customer for partners.manage', async () => {
    api([], { stats: { ...STATS, active_count: figure(0), receivables_total: figure('0.0000') } });
    open();
    expect(await screen.findByText('لا يوجد عملاء بعد. أضف أول عميل لتصدر له فاتورة')).toBeInTheDocument();
    expect(screen.getAllByRole('link', { name: 'عميل جديد' }).length).toBeGreaterThan(1);
  });

  it('a search with no match says so and offers "مسح التصفية"', async () => {
    api([]);
    open('/partners?kind=customer&filter[is_active]=1&search=xyz');
    expect(await screen.findByText('لا نتائج بهذا البحث')).toBeInTheDocument();
    expect(screen.getAllByRole('button', { name: 'مسح التصفية' }).length).toBeGreaterThan(0);
  });

  it('n opens "عميل جديد" when the focus is not in a field, and / focuses the search', async () => {
    api([customer(1)]);
    const router = open();
    await rowOf('عميل رقم 1');
    fireEvent.keyDown(document.body, { key: '/' });
    expect(document.activeElement).toBe(screen.getByRole('searchbox'));
    fireEvent.keyDown(screen.getByRole('searchbox'), { key: 'n' });
    expect(router.state.location.pathname).toBe('/partners');
    fireEvent.keyDown(document.body, { key: 'ى', code: 'KeyN' });
    await waitFor(() => expect(router.state.location.pathname).toBe('/partners/new'));
    expect(router.state.location.search).toBe('?kind=customer');
  });

  it('Space ticks the focused row', async () => {
    api([customer(1), customer(2)]);
    open();
    const row = await rowOf('عميل رقم 2');
    row.focus();
    fireEvent.keyDown(row, { key: ' ' });
    await waitFor(() => expect(within(row).getByRole('checkbox')).toBeChecked());
  });

  it('on a phone each party is a card: code, name, phone, and the balance with its side', async () => {
    api([customer(1, { receivable_balance: '6200.0000', receivable_side: 'debit' })]);
    open();
    await table();
    const [card] = within(screen.getByRole('list', { name: 'العملاء' })).getAllByRole('listitem');
    for (const text of ['C001', 'عميل رقم 1', '0599123456', '6,200.00', 'مدين']) expect(card).toHaveTextContent(text);
  });
});

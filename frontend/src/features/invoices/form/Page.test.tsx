import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse, type JsonBodyType } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeAll, describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { meAnswers } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S3-06 Sales invoice form, part 1 (docs/screens/S3.md, PK-07-P4-02) on the invoices API mocked as it
// answers (decisions 152, 155): `POST`, `GET`, `PUT`, `DELETE /api/v1/invoices` and the approve route. The
// mock keeps its invoices, so a draft saved by an answer that never arrived is there to be found. No total
// is shown or calculated: the amounts come with the preview in PK-07-P4-03.

beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});

const currency = (id: number, code: string, decimal_places: number, is_base = false) => ({ id, code, name_ar: code, name_en: code, symbol: code, decimal_places, is_base, is_active: true, latest_rate: null, latest_rate_date: null });
const ILS = currency(1, 'ILS', 2, true);
const USD = currency(2, 'USD', 2);
const JOD = currency(3, 'JOD', 3);
const ACCOUNTS = [
  { id: 41, code: '4101', name_ar: 'المبيعات', currency: null },
  { id: 42, code: '4102', name_ar: 'إيراد الخدمات', currency: null },
];
const partner = (id: number, code: string, name: string, extra: Record<string, unknown> = {}) => ({ id, code, name, is_customer: true, is_supplier: false, tax_number: null as string | null, address: null as string | null, phone: null, currency: null as { id: number; code: string } | null, is_active: true, ...extra });
const NOOR = partner(1, 'C-001', 'شركة النور', { tax_number: '562871234', address: 'رام الله، شارع الإرسال' });
const DOLLAR = partner(2, 'C-002', 'مؤسسة الريان', { currency: { id: 2, code: 'USD' } });
const NEWCOMER = partner(9, 'C-009', 'مكتبة الأمل', { currency: { id: 3, code: 'JOD' } });
const PARTNERS = [NOOR, DOLLAR];
const YEAR = { id: 7, name: '2026', start_date: '2026-01-01', end_date: '2026-12-31', status: 'open', closed_at: null, closed_by: null, closing_entry: null };

type Item = { description: string; account_id: number; cost_center_id: number | null; quantity: string; unit_price: string; discount_amount: string | null; tax_id: number | null };
type Body = {
  type?: string; partner_id: number; invoice_date: string; due_date: string | null; branch_id: number | null; currency_id: number;
  exchange_rate: string | null; prices_include_tax: boolean; notes: string | null; items: Item[];
};
type Invoice = Record<string, unknown> & { id: number; status: string };

const item = (n: number, extra: Record<string, unknown> = {}) => ({
  id: 100 + n, line_no: n, description: 'استشارة', account: { id: 41, code: '4101', name_ar: 'المبيعات' }, cost_center: null, quantity: '3.0000', unit_price: '333.3300',
  discount_amount: '0.0000', tax: null, tax_rate: '0.0000', line_subtotal: '999.9900', tax_amount: '0.0000', line_total: '999.9900', original_item_id: null, returned_quantity: null, returnable_quantity: null, ...extra,
});
const invoice = (id: number, extra: Record<string, unknown> = {}): Invoice => ({
  id, type: 'sales', number: null, status: 'draft', invoice_date: '2026-03-15', due_date: '2026-04-14', branch: { id: 1, name: 'الفرع الرئيسي' },
  partner: { id: 1, code: 'C-001', name: 'شركة النور', tax_number: '562871234', address: 'رام الله، شارع الإرسال', phone: null },
  currency: { id: 1, code: 'ILS', decimal_places: 2 }, exchange_rate: '1.00000000', prices_include_tax: false, reference: null, notes: 'شكراً لتعاملكم', total: '999.9900', base_total: '999.9900',
  created_by: { id: 1, name: 'سامر خليل' }, approved_by: null, approved_at: null, journal_entry: null, can: { update: true, approve: true, delete: true, return: false, settle: false }, items: [item(1)], returns: [], ...extra,
});
/** What the server holds of a body it accepted. */
const stored = (id: number, body: Body): Invoice => {
  const party = [...PARTNERS, NEWCOMER].find((p) => p.id === body.partner_id)!;
  const own = [ILS, USD, JOD].find((c) => c.id === body.currency_id)!;
  return invoice(id, {
    invoice_date: body.invoice_date, due_date: body.due_date, branch: body.branch_id ? { id: 1, name: 'الفرع الرئيسي' } : null, partner: party, currency: { id: own.id, code: own.code, decimal_places: own.decimal_places },
    exchange_rate: own.is_base ? '1.00000000' : `${body.exchange_rate}000000`, prices_include_tax: body.prices_include_tax, notes: body.notes,
    items: body.items.map((line, n) => item(n + 1, { description: line.description, account: ACCOUNTS.find((a) => a.id === line.account_id), quantity: `${line.quantity}.0000`, unit_price: `${line.unit_price}00` })),
  });
};

type Answer = { status: number; body: JsonBodyType };
type Reply = Answer | 'lost' | undefined;
const refused = (code: string, status: number, errors: Record<string, string[]>): Answer => ({ status, body: { message: Object.values(errors)[0]?.[0] ?? 'مرفوض', code, errors } });
const NOT_DRAFT: Answer = { status: 409, body: { message: 'لا يُعدَّل إلا المسودة', code: 'document_not_draft' } };
const MISSING: Answer = { status: 404, body: { message: 'غير موجود', code: 'not_found' } };

function api({ me = meAnswers.owner as JsonBodyType, invoices = [] as Invoice[], create, update, approve, rates = {} as Record<string, string | null> }: {
  me?: JsonBodyType; invoices?: Invoice[]; create?: (n: number) => Reply; update?: () => Reply; approve?: () => Reply; rates?: Record<string, string | null>;
} = {}) {
  const sent: string[] = [];
  const bodies: Body[] = [];
  const accountReads: URLSearchParams[] = [];
  const state = { invoices: [...invoices], creates: 0, partners: [...PARTNERS] };
  const find = (id: unknown) => state.invoices.find((i) => String(i.id) === String(id));
  const page = <T,>(data: T[]) => HttpResponse.json({ data, meta: { page: 1, per_page: 100, total: data.length } });
  const reply = (answer: Reply) => (answer === 'lost' ? HttpResponse.error() : answer && HttpResponse.json(answer.body, { status: answer.status }));
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json(me)),
    http.get('*/api/v1/fiscal-years', () => HttpResponse.json({ data: [YEAR], meta: { page: 1, per_page: 100, total: 1, next_year: { name: '', start_date: '', end_date: '' } } })),
    http.get('*/api/v1/branches', () => page([{ id: 1, code: '01', name: 'الفرع الرئيسي', address: null, phone: null, is_default: true, is_active: true }])),
    http.get('*/api/v1/currencies', () => page([ILS, USD, JOD])),
    http.get('*/api/v1/exchange-rates/latest', ({ request }) => {
      const q = new URL(request.url).searchParams;
      const rate = rates[`${q.get('currency_id')} ${q.get('date')}`] ?? rates[q.get('currency_id')!] ?? null;
      return HttpResponse.json({ data: rate && { rate, rate_date: q.get('date') } });
    }),
    http.get('*/api/v1/accounts', ({ request }) => {
      const q = new URL(request.url).searchParams;
      accountReads.push(q);
      return page(ACCOUNTS.filter((a) => a.name_ar.includes(q.get('search') ?? '') || a.code.includes(q.get('search') ?? '')));
    }),
    http.get('*/api/v1/partners', ({ request }) => page(state.partners.filter((p) => p.name.includes(new URL(request.url).searchParams.get('search') ?? '')))),
    http.get('*/api/v1/partners/:id', ({ params }) => {
      const found = state.partners.find((p) => String(p.id) === params.id);
      return found ? HttpResponse.json({ data: found }) : HttpResponse.json(MISSING.body, { status: 404 });
    }),
    http.post('*/api/v1/partners', () => {
      state.partners.push(NEWCOMER);
      return HttpResponse.json({ data: NEWCOMER }, { status: 201 });
    }),
    http.get('*/api/v1/invoices', ({ request }) => {
      const q = new URL(request.url).searchParams;
      const rows = state.invoices.filter((i) => (!q.get('filter[status]') || i.status === q.get('filter[status]')) && (!q.get('filter[partner_id]') || String((i.partner as { id: number }).id) === q.get('filter[partner_id]')));
      return HttpResponse.json({ data: rows.map((i) => ({ paid_amount: '0.0000', open_balance: null, is_overdue: false, ...i })), meta: { page: 1, per_page: 25, total: rows.length, currency_code: 'ILS' } });
    }),
    http.post('*/api/v1/invoices/:id/approve', ({ params }) => {
      sent.push(`approve ${String(params.id)}`);
      const answer = approve?.();
      if (answer && answer !== 'lost') return reply(answer);
      const found = find(params.id)!;
      Object.assign(found, { status: 'approved', number: 'SI-2026-00001', approved_by: { id: 1, name: 'سامر خليل' } });
      return reply(answer) ?? HttpResponse.json({ data: { ...found } });
    }),
    http.post('*/api/v1/invoices', async ({ request }) => {
      const body = (await request.json()) as Body;
      sent.push('create');
      bodies.push(body);
      state.creates += 1;
      const answer = create?.(state.creates);
      if (answer && answer !== 'lost') return reply(answer);
      const saved = stored(10 + state.creates, body);
      state.invoices.push(saved);
      return reply(answer) ?? HttpResponse.json({ data: { ...saved } }, { status: 201 });
    }),
    http.get('*/api/v1/invoices/:id', ({ params }) => {
      const found = find(params.id);
      return found ? HttpResponse.json({ data: { ...found } }) : HttpResponse.json(MISSING.body, { status: 404 });
    }),
    http.put('*/api/v1/invoices/:id', async ({ params, request }) => {
      sent.push(`update ${String(params.id)}`);
      const body = (await request.json()) as Body;
      bodies.push(body);
      const answer = update?.();
      if (answer && answer !== 'lost') return reply(answer);
      const saved = stored(Number(params.id), body);
      state.invoices = state.invoices.map((i) => (i.id === saved.id ? saved : i));
      return reply(answer) ?? HttpResponse.json({ data: { ...saved } });
    }),
    http.delete('*/api/v1/invoices/:id', ({ params }) => {
      sent.push(`delete ${String(params.id)}`);
      const found = find(params.id);
      if (!found) return reply(MISSING);
      if (found.status !== 'draft') return reply(NOT_DRAFT);
      state.invoices = state.invoices.filter((i) => i !== found);
      return HttpResponse.json({ data: { deleted: true } });
    }),
  );
  return { sent, bodies, accountReads, state };
}

function open(path: string | { pathname: string; state: unknown }, before: string[] = []) {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [...before, path], initialIndex: before.length });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

const field = (name: string) => screen.findByLabelText(new RegExp(`^${name}`), { selector: 'input' });
const cell = (header: string, n: number) => screen.findByRole(header === 'حساب الإيراد' ? 'combobox' : 'textbox', { name: `${header}، السطر ${n}` });
const button = (name: string) => screen.getAllByRole('button', { name })[0]!;
const type = async (box: Promise<HTMLElement>, value: string) => {
  const input = await box;
  fireEvent.change(input, { target: { value } });
  fireEvent.blur(input);
};
const choose = async (box: Promise<HTMLElement>, name: string) => {
  fireEvent.change(await box, { target: { value: name } });
  fireEvent.click(await screen.findByRole('option', { name: new RegExp(name) }));
};
/** A new invoice's customer and its one line: 3 × 333.33 on 4101. */
async function fill(customer = 'شركة النور') {
  await choose(field('العميل'), customer);
  await fillLine();
}
async function fillLine() {
  await type(cell('البيان', 1), 'استشارة');
  await choose(cell('حساب الإيراد', 1), 'المبيعات');
  await type(cell('الكمية', 1), '3');
  await type(cell('سعر الوحدة', 1), '333.33');
}
/** The saved draft's form, past its loading state, which has the same title. */
const draftForm = () => screen.findByRole('button', { name: 'المزيد' });
const at = (router: ReturnType<typeof open>, path: string) => waitFor(() => expect(router.state.location.pathname).toBe(path));
const confirm = async (name: string) => fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name }));

describe('S3-06 Sales invoice form, part 1', () => {
  it('a supplier as customer shows partner_kind_mismatch beside it', async () => {
    const message = 'الطرف يجب أن يكون عميلاً نشطاً';
    api({ create: () => refused('partner_kind_mismatch', 422, { partner_id: [message] }) });
    const router = open('/sales-invoices/new');
    await fill();
    fireEvent.click(button('حفظ كمسودة'));
    const customer = await field('العميل');
    await waitFor(() => expect(customer).toHaveAccessibleDescription(expect.stringContaining(message)));
    expect(customer).toHaveAttribute('aria-invalid', 'true');
    expect(customer).toHaveValue('شركة النور');
    expect(await cell('سعر الوحدة', 1)).toHaveValue('333.33');
    expect(router.state.location.pathname).toBe('/sales-invoices/new');
    // The refused field takes the focus.
    await waitFor(() => expect(customer).toHaveFocus());
  });

  it('a zero price is refused on approval and stays a draft', async () => {
    const message = 'أسطر الفاتورة غير صالحة';
    const { sent } = api({ approve: () => refused('invoice_lines_invalid', 422, { items: [message] }) });
    const router = open('/sales-invoices/new');
    await fill();
    await type(cell('سعر الوحدة', 1), '0');
    fireEvent.click(button('اعتماد'));
    await at(router, '/sales-invoices/11/edit');
    await confirm('اعتماد');
    expect(await screen.findByText(message)).toBeInTheDocument();
    await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
    expect(router.state.location.pathname).toBe('/sales-invoices/11/edit');
    expect(screen.getByText('مسودة')).toBeInTheDocument();
    // The same draft goes on: approving again saves nothing new.
    fireEvent.click(button('اعتماد'));
    await confirm('اعتماد');
    await waitFor(() => expect(sent).toEqual(['create', 'approve 11', 'approve 11']));
  });

  it('approving opens S3-09 with SI-2026-00001', async () => {
    const { sent } = api({ invoices: [invoice(5)] });
    const router = open('/sales-invoices/5/edit');
    await draftForm();
    fireEvent.click(button('اعتماد'));
    const dialog = await screen.findByRole('alertdialog');
    // What will be booked, with no amount until the preview gives it (PK-07-P4-03).
    expect(dialog).toHaveTextContent('ستُعتمد الفاتورة بتاريخ 15/03/2026');
    expect(dialog).toHaveTextContent('ذمم العميل «شركة النور»');
    expect(dialog).toHaveTextContent('لا تُعدَّل بعد الاعتماد، وتُصحَّح بمرتجع');
    expect(dialog).not.toHaveTextContent('999');
    expect(within(dialog).getByRole('button', { name: 'إلغاء' })).toHaveFocus();
    fireEvent.click(within(dialog).getByRole('button', { name: 'اعتماد' }));
    await at(router, '/invoices/5');
    expect(await screen.findByText('تم اعتماد الفاتورة SI-2026-00001')).toBeInTheDocument();
    // An unchanged draft is not saved again first.
    expect(sent).toEqual(['approve 5']);
  });

  it("an approved invoice's edit route opens S3-09", async () => {
    api({ invoices: [invoice(5, { status: 'approved', number: 'SI-2026-00001' })] });
    const router = open('/sales-invoices/5/edit');
    await at(router, '/invoices/5');
    expect(screen.queryByText(/اعتمد/)).not.toBeInTheDocument();
  });

  it('a viewer gets the 403 page', async () => {
    const { sent } = api({ me: meAnswers.viewer });
    open('/sales-invoices/new');
    expect(await screen.findByRole('heading', { name: /لا تملك صلاحية/ })).toBeInTheDocument();
    expect(sent).toEqual([]);
  });

  it('a read-only company gets the subscription page', async () => {
    api({ me: meAnswers.read_only });
    open('/sales-invoices/new');
    expect(await screen.findByRole('heading', { name: /للقراءة فقط/ })).toBeInTheDocument();
  });

  it('saves a new draft with what the screen holds, and opens its edit route', async () => {
    const { bodies, accountReads } = api();
    const router = open('/sales-invoices/new');
    const customer = await field('العميل');
    await waitFor(() => expect(customer).toHaveFocus());
    await fill();
    // The customer's tax number and address, under the customer.
    expect(await screen.findByText(/562871234/)).toBeInTheDocument();
    expect(screen.getByText(/رام الله، شارع الإرسال/)).toBeInTheDocument();
    expect(Object.fromEntries(accountReads.at(-1)!)).toMatchObject({ 'filter[type]': 'revenue', 'filter[postable]': '1', 'filter[exclude_system]': '1', 'filter[usable_currency_id]': '1' });
    await type(field('تاريخ الفاتورة'), '15/03/2026');
    await type(field('تاريخ الاستحقاق'), '14/04/2026');
    fireEvent.click(screen.getByRole('switch', { name: 'الأسعار شاملة الضريبة' }));
    fireEvent.change(screen.getByRole('textbox', { name: 'ملاحظات' }), { target: { value: ' التسليم خلال أسبوع ' } });
    expect(screen.getByText('تغييرات غير محفوظة')).toBeInTheDocument();
    fireEvent.click(button('حفظ كمسودة'));
    await at(router, '/sales-invoices/11/edit');
    expect(await screen.findByText('تم حفظ المسودة')).toBeInTheDocument();
    await draftForm();
    expect(screen.queryByText('تغييرات غير محفوظة')).not.toBeInTheDocument();
    expect(bodies).toEqual([
      {
        type: 'sales', partner_id: 1, invoice_date: '2026-03-15', due_date: '2026-04-14', branch_id: null, currency_id: 1, exchange_rate: null, prices_include_tax: true, notes: 'التسليم خلال أسبوع',
        items: [{ description: 'استشارة', account_id: 41, cost_center_id: null, quantity: '3', unit_price: '333.33', discount_amount: null, tax_id: null }],
      },
    ]);
  });

  it('shows no total before the server gives one', async () => {
    api({ invoices: [invoice(5)] });
    open('/sales-invoices/5/edit');
    await draftForm();
    expect(await cell('الكمية', 1)).toHaveValue('3');
    expect(await cell('سعر الوحدة', 1)).toHaveValue('333.33');
    expect(document.body).not.toHaveTextContent('999.99');
  });

  it('a save keeps the discount, tax and cost center of a line, which this screen does not show yet', async () => {
    const { bodies } = api({ invoices: [invoice(5, { items: [item(1, { cost_center: { id: 8, code: 'CC-01', name: 'الإدارة' }, discount_amount: '10.0000', tax: { id: 6, code: 'VAT16', name: 'ضريبة' } })] })] });
    open('/sales-invoices/5/edit');
    await draftForm();
    await type(cell('البيان', 1), 'استشارة مالية');
    fireEvent.click(button('حفظ كمسودة'));
    await waitFor(() => expect(bodies).toHaveLength(1));
    expect(bodies[0]!.items).toEqual([{ description: 'استشارة مالية', account_id: 41, cost_center_id: 8, quantity: '3', unit_price: '333.33', discount_amount: '10.0000', tax_id: 6 }]);
    expect(bodies[0]).not.toHaveProperty('type');
  });

  it('a missing field is said beside it in Arabic before anything is sent, and the first takes the focus', async () => {
    const { sent } = api();
    open('/sales-invoices/new');
    await field('العميل');
    fireEvent.click(button('حفظ كمسودة'));
    const customer = await field('العميل');
    await waitFor(() => expect(customer).toHaveAccessibleDescription('اختر العميل'));
    expect(await cell('البيان', 1)).toHaveAccessibleDescription('أدخل بيان السطر');
    expect(await cell('حساب الإيراد', 1)).toHaveAccessibleDescription('اختر الحساب');
    expect(await cell('سعر الوحدة', 1)).toHaveAccessibleDescription('أدخل السعر');
    expect(screen.getByText(/لم تُحفظ الفاتورة/)).toBeInTheDocument();
    await waitFor(() => expect(customer).toHaveFocus());
    expect(sent).toEqual([]);
    // A corrected field drops its error.
    await type(cell('البيان', 1), 'استشارة');
    await waitFor(async () => expect(await cell('البيان', 1)).not.toHaveAttribute('aria-invalid'));
  });

  it('a due date that is no date is refused, never dropped in silence', async () => {
    const { sent } = api();
    open('/sales-invoices/new');
    await fill();
    await type(field('تاريخ الاستحقاق'), '31/02/2026');
    fireEvent.click(button('حفظ كمسودة'));
    const due = await field('تاريخ الاستحقاق');
    await waitFor(() => expect(due).toHaveAccessibleDescription('اكتب تاريخاً صحيحاً، أو اترك الحقل فارغاً'));
    expect(due).toHaveValue('31/02/2026');
    expect(sent).toEqual([]);
  });

  it("the server's errors show beside their line and their date, and what has no place at the top with its line", async () => {
    const errors = { 'items.1.account_id': ['الحساب معطَّل ولا يقبل حركات جديدة'], 'items.0.tax_id': ['الضريبة غير صالحة'], invoice_date: ['الفترة مقفلة'] };
    api({ invoices: [invoice(5, { items: [item(1), item(2)] })], update: () => refused('validation_failed', 422, errors) });
    open('/sales-invoices/5/edit');
    await draftForm();
    fireEvent.click(button('حفظ كمسودة'));
    await waitFor(async () => expect(await cell('حساب الإيراد', 2)).toHaveAccessibleDescription('الحساب معطَّل ولا يقبل حركات جديدة'));
    expect(await cell('حساب الإيراد', 1)).not.toHaveAttribute('aria-invalid');
    expect(await field('تاريخ الفاتورة')).toHaveAccessibleDescription('الفترة مقفلة');
    expect(screen.getByRole('alert')).toHaveTextContent('السطر 1: الضريبة غير صالحة');
  });

  it('a year closed between the save and the approval is said beside the date, and the draft stays', async () => {
    api({ invoices: [invoice(5)], approve: () => refused('year_closed', 409, { invoice_date: ['السنة المالية مقفلة ولا تقبل حركات'] }) });
    const router = open('/sales-invoices/5/edit');
    await draftForm();
    fireEvent.click(button('اعتماد'));
    await confirm('اعتماد');
    const date = await field('تاريخ الفاتورة');
    await waitFor(() => expect(date).toHaveAccessibleDescription('السنة المالية مقفلة ولا تقبل حركات'));
    await waitFor(() => expect(date).toHaveFocus());
    expect(router.state.location.pathname).toBe('/sales-invoices/5/edit');
  });

  it('a refused save stops the approval: nothing is asked and nothing approved', async () => {
    const { sent } = api({ create: () => refused('period_locked', 409, { invoice_date: ['الفترة مقفلة'] }) });
    open('/sales-invoices/new');
    await fill();
    fireEvent.click(button('اعتماد'));
    const date = await field('تاريخ الفاتورة');
    await waitFor(() => expect(date).toHaveAccessibleDescription('الفترة مقفلة'));
    expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
    expect(sent).toEqual(['create']);
  });

  it('a double click saves one draft', async () => {
    const { sent } = api();
    const router = open('/sales-invoices/new');
    await fill();
    fireEvent.click(button('حفظ كمسودة'));
    fireEvent.click(button('حفظ كمسودة'));
    fireEvent.keyDown(await field('العميل'), { key: 's', ctrlKey: true });
    await at(router, '/sales-invoices/11/edit');
    await draftForm();
    expect(sent).toEqual(['create']);
  });

  it('an answer lost after the server saved: saving again goes on with that draft, never a second one', async () => {
    const { sent, bodies, state } = api({ create: () => 'lost' });
    const router = open('/sales-invoices/new');
    await fill();
    fireEvent.click(button('حفظ كمسودة'));
    expect(await screen.findByText(/قد تكون المسودة حُفظت/)).toBeInTheDocument();
    expect(router.state.location.pathname).toBe('/sales-invoices/new');
    // What is typed since goes into the draft that was saved.
    await type(cell('سعر الوحدة', 1), '400');
    fireEvent.click(button('حفظ كمسودة'));
    await at(router, '/sales-invoices/11/edit');
    expect(sent).toEqual(['create', 'update 11']);
    expect(bodies[1]!.items[0]!.unit_price).toBe('400.00');
    expect(state.invoices).toHaveLength(1);
  });

  it('a save that never reached the server is sent again, whatever drafts the customer has', async () => {
    // The first POST fails before the server saves; an older draft of the customer is not taken for it.
    let first = true;
    const { sent, state } = api({ invoices: [invoice(5)] });
    server.use(
      http.post('*/api/v1/invoices', () => {
        if (!first) return undefined;
        first = false;
        return HttpResponse.error();
      }),
    );
    const router = open('/sales-invoices/new');
    await fill();
    fireEvent.click(button('حفظ كمسودة'));
    await screen.findByText(/قد تكون المسودة حُفظت/);
    fireEvent.click(button('حفظ كمسودة'));
    await at(router, '/sales-invoices/11/edit');
    expect(sent).toEqual(['create']);
    expect(state.invoices).toHaveLength(2);
  });

  it('an approval whose answer was lost opens S3-09 of the approved invoice', async () => {
    const { sent } = api({ invoices: [invoice(5)], approve: () => 'lost' });
    const router = open('/sales-invoices/5/edit');
    await draftForm();
    fireEvent.click(button('اعتماد'));
    await confirm('اعتماد');
    await at(router, '/invoices/5');
    expect(await screen.findByText('تم اعتماد الفاتورة SI-2026-00001')).toBeInTheDocument();
    expect(sent).toEqual(['approve 5']);
  });

  it('a draft another user approved meanwhile: the save opens S3-09 and says so', async () => {
    const { state } = api({ invoices: [invoice(5)], update: () => NOT_DRAFT });
    const router = open('/sales-invoices/5/edit');
    await draftForm();
    await type(cell('البيان', 1), 'تعديل');
    Object.assign(state.invoices[0]!, { status: 'approved', number: 'SI-2026-00004', approved_by: { id: 2, name: 'ليلى حداد' } });
    fireEvent.click(button('حفظ كمسودة'));
    await at(router, '/invoices/5');
    expect(await screen.findByText(/اعتُمدت هذه الفاتورة برقم SI-2026-00004 \(⁨ليلى حداد⁩\)/)).toBeInTheDocument();
  });

  it('a draft another user deleted meanwhile: what was typed stays, and saving makes a new draft of it', async () => {
    const { sent, state, bodies } = api({ invoices: [invoice(5)], update: () => MISSING });
    const router = open('/sales-invoices/5/edit');
    await draftForm();
    await type(cell('البيان', 1), 'تعديل');
    state.invoices = [];
    fireEvent.click(button('حفظ كمسودة'));
    expect(await screen.findByText(/حُذفت هذه المسودة/)).toBeInTheDocument();
    // It goes on as a new invoice, whose reload or return from S3-02 cannot end on the deleted draft's 404.
    await at(router, '/sales-invoices/new');
    await waitFor(async () => expect(await cell('البيان', 1)).toHaveValue('تعديل'));
    expect(screen.getByText('تغييرات غير محفوظة')).toBeInTheDocument();
    fireEvent.click(button('حفظ كمسودة'));
    await at(router, '/sales-invoices/11/edit');
    expect(sent).toEqual(['update 5', 'create']);
    expect(bodies[1]).toMatchObject({ type: 'sales', items: [{ description: 'تعديل' }] });
  });

  it('deletes the draft after a confirmation and opens S3-05; one already deleted ends there too', async () => {
    for (const gone of [false, true]) {
      const { sent, state } = api({ invoices: [invoice(5)] });
      const router = open('/sales-invoices/5/edit');
      await draftForm();
      if (gone) state.invoices = [];
      fireEvent.pointerDown(screen.getByRole('button', { name: 'المزيد' }), { button: 0, ctrlKey: false });
      fireEvent.click(await screen.findByRole('menuitem', { name: 'حذف المسودة' }));
      await confirm('حذف المسودة');
      await at(router, '/sales-invoices');
      expect(sent).toEqual(['delete 5']);
      cleanup();
    }
  });

  it('the currency follows the customer, its rate the date, and a rate typed by hand stays', async () => {
    const { bodies } = api({ rates: { '2 2026-03-15': '3.70000000', '2 2026-03-20': '3.75000000', '2 2026-01-02': null } });
    open('/sales-invoices/new');
    await type(field('تاريخ الفاتورة'), '15/03/2026');
    expect(screen.queryByLabelText(/^سعر الصرف/)).not.toBeInTheDocument();
    await choose(field('العميل'), 'مؤسسة الريان');
    await waitFor(() => expect(screen.getByRole('combobox', { name: 'العملة' })).toHaveTextContent('USD'));
    const rate = await field('سعر الصرف');
    await waitFor(() => expect(rate).toHaveValue('3.70'));
    await type(field('تاريخ الفاتورة'), '20/03/2026');
    await waitFor(() => expect(rate).toHaveValue('3.75'));
    // No rate on or before the date: the field asks for one.
    await type(field('تاريخ الفاتورة'), '02/01/2026');
    await waitFor(() => expect(rate).toHaveValue(''));
    expect(rate).toHaveAccessibleDescription(/لا سعر محفوظ/);
    await type(field('سعر الصرف'), '٣٫٨');
    expect(rate).toHaveValue('3.8');
    await type(field('تاريخ الفاتورة'), '15/03/2026');
    await act(() => new Promise((resolve) => setTimeout(resolve, 100)));
    expect(rate).toHaveValue('3.8');
    await fillLine();
    fireEvent.click(button('حفظ كمسودة'));
    await waitFor(() => expect(bodies).toHaveLength(1));
    expect(bodies[0]).toMatchObject({ partner_id: 2, currency_id: 2, exchange_rate: '3.8' });
  });

  it('a foreign currency without a rate is refused beside the rate before anything is sent', async () => {
    const { sent } = api();
    open('/sales-invoices/new');
    await fill('مؤسسة الريان');
    fireEvent.click(button('حفظ كمسودة'));
    const rate = await field('سعر الصرف');
    await waitFor(() => expect(rate).toHaveAccessibleDescription(expect.stringContaining('أدخل سعر الصرف')));
    expect(sent).toEqual([]);
  });

  it('"عميل جديد" comes back with the new customer chosen and what was typed kept', async () => {
    const { bodies } = api({ rates: { 3: '5.20000000' } });
    const router = open('/sales-invoices/new');
    await fill();
    await type(field('تاريخ الفاتورة'), '15/03/2026');
    fireEvent.click(await field('العميل'));
    fireEvent.click(await screen.findByRole('option', { name: 'عميل جديد' }));
    // Nothing is lost by going, so nothing is asked.
    await at(router, '/partners/new');
    expect(router.state.location.search).toBe('?kind=customer&returnTo=%2Fsales-invoices%2Fnew');
    fireEvent.change(await field('الرمز'), { target: { value: 'C-009' } });
    fireEvent.change(await field('الاسم'), { target: { value: 'مكتبة الأمل' } });
    fireEvent.click(button('حفظ'));
    await at(router, '/sales-invoices/new');
    await waitFor(async () => expect(await field('العميل')).toHaveValue('مكتبة الأمل'));
    expect(await field('تاريخ الفاتورة')).toHaveValue('15/03/2026');
    expect(await cell('البيان', 1)).toHaveValue('استشارة');
    expect(await cell('حساب الإيراد', 1)).toHaveValue('المبيعات');
    // Shown with the three places of the dinar its customer brought.
    expect(await cell('سعر الوحدة', 1)).toHaveValue('333.330');
    // Its currency and that currency's rate, as for a customer picked from the list.
    await waitFor(async () => expect(await field('سعر الصرف')).toHaveValue('5.20'));
    expect(screen.getByText('تغييرات غير محفوظة')).toBeInTheDocument();
    fireEvent.click(button('حفظ كمسودة'));
    await waitFor(() => expect(bodies).toHaveLength(1));
    expect(bodies[0]).toMatchObject({ partner_id: 9, currency_id: 3, exchange_rate: '5.20', invoice_date: '2026-03-15', items: [{ description: 'استشارة', quantity: '3' }] });
  });

  it('"إلغاء" on the customer form, and the back button, bring back what was typed with the customer of before', async () => {
    for (const how of ['cancel', 'back'] as const) {
      api({ invoices: [invoice(5)] });
      const router = open('/sales-invoices/5/edit', ['/sales-invoices']);
      await draftForm();
      await type(cell('البيان', 1), 'تعديل');
      fireEvent.click(await field('العميل'));
      fireEvent.click(await screen.findByRole('option', { name: 'عميل جديد' }));
      await at(router, '/partners/new');
      await field('الرمز');
      if (how === 'cancel') fireEvent.click(button('إلغاء'));
      else await act(() => router.navigate(-1));
      await at(router, '/sales-invoices/5/edit');
      await waitFor(async () => expect(await cell('البيان', 1)).toHaveValue('تعديل'));
      expect(await field('العميل')).toHaveValue('شركة النور');
      expect(screen.getByText('تغييرات غير محفوظة')).toBeInTheDocument();
      cleanup();
    }
  });

  it('data entry, who may not add a customer, is not offered "عميل جديد"', async () => {
    api({ me: meAnswers.data_entry });
    open('/sales-invoices/new');
    fireEvent.click(await field('العميل'));
    expect(await screen.findByRole('option', { name: /شركة النور/ })).toBeInTheDocument();
    expect(screen.queryByRole('option', { name: 'عميل جديد' })).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'اعتماد' })).toBeInTheDocument();
  });

  it('the customer of the address is chosen with its currency, and the focus starts on the first line', async () => {
    api({ rates: { 2: '3.70000000' } });
    const router = open('/sales-invoices/new?partner_id=2', ['/partners']);
    await waitFor(async () => expect(await field('العميل')).toHaveValue('مؤسسة الريان'));
    await waitFor(async () => expect(await field('سعر الصرف')).toHaveValue('3.70'));
    expect(await cell('البيان', 1)).toHaveFocus();
    // Nothing typed yet: leaving asks nothing.
    expect(screen.queryByText('تغييرات غير محفوظة')).not.toBeInTheDocument();
    await act(() => router.navigate(-1));
    await at(router, '/partners');
  });

  it('a new line proposes the description and account of the line before it, and Ctrl+Enter asks for the approval', async () => {
    api();
    const router = open('/sales-invoices/new');
    await fill();
    fireEvent.click(button('إضافة سطر'));
    expect(await cell('البيان', 2)).toHaveValue('استشارة');
    expect(await cell('حساب الإيراد', 2)).toHaveValue('المبيعات');
    expect(await cell('الكمية', 2)).toHaveValue('1');
    expect(await cell('سعر الوحدة', 2)).toHaveValue('');
    await type(cell('سعر الوحدة', 2), '10');
    fireEvent.keyDown(await cell('سعر الوحدة', 2), { key: 'Enter', ctrlKey: true });
    await at(router, '/sales-invoices/11/edit');
    expect(await screen.findByRole('alertdialog')).toHaveTextContent('ستُعتمد الفاتورة');
  });

  it('a changed form asks before leaving', async () => {
    const { sent } = api();
    const router = open('/sales-invoices/new', ['/sales-invoices']);
    await type(cell('البيان', 1), 'مسودة');
    void router.navigate(-1);
    const dialog = await screen.findByRole('alertdialog');
    expect(dialog).toHaveTextContent('لديك تغييرات غير محفوظة');
    fireEvent.click(within(dialog).getByRole('button', { name: 'إلغاء' }));
    expect(router.state.location.pathname).toBe('/sales-invoices/new');
    expect(await cell('البيان', 1)).toHaveValue('مسودة');
    expect(sent).toEqual([]);
  });

  it("another company's invoice and a purchase invoice are the 404 page, and a failed load offers a retry", async () => {
    api({ invoices: [invoice(5), invoice(7, { type: 'purchase' })] });
    for (const id of [77, 7]) {
      open(`/sales-invoices/${id}/edit`);
      expect(await screen.findByRole('heading', { name: 'الصفحة غير موجودة' })).toBeInTheDocument();
      cleanup();
    }
    let failing = true;
    server.use(http.get('*/api/v1/invoices/5', () => (failing ? HttpResponse.json({ message: 'خطأ' }, { status: 409 }) : undefined)));
    open('/sales-invoices/5/edit');
    const again = await screen.findByRole('button', { name: 'إعادة المحاولة' });
    failing = false;
    fireEvent.click(again);
    await draftForm();
  });

  // What the reviews found (each seen failing before its fix).

  it('two answers lost in a row, the save and the one after it, still leave one draft', async () => {
    let updates = 0;
    const { sent, state } = api({ create: () => 'lost', update: () => ((updates += 1) === 1 ? 'lost' : undefined) });
    const router = open('/sales-invoices/new');
    await fill();
    for (const price of ['400', '500']) {
      fireEvent.click(button('حفظ كمسودة'));
      await screen.findByText(/قد تكون المسودة حُفظت/);
      await waitFor(() => expect(button('حفظ كمسودة')).toBeEnabled());
      await type(cell('سعر الوحدة', 1), price);
    }
    fireEvent.click(button('حفظ كمسودة'));
    await at(router, '/sales-invoices/11/edit');
    expect(sent).toEqual(['create', 'update 11', 'update 11']);
    expect(state.invoices).toHaveLength(1);
  });

  it('a lost draft is found though the server dropped an invisible mark at the end of a text', async () => {
    const { sent, state } = api({ create: () => 'lost' });
    const router = open('/sales-invoices/new');
    await fill();
    await type(cell('البيان', 1), 'استشارة\u200f');
    fireEvent.click(button('حفظ كمسودة'));
    await screen.findByText(/قد تكون المسودة حُفظت/);
    (state.invoices[0]!.items as Item[])[0]!.description = 'استشارة';
    fireEvent.click(button('حفظ كمسودة'));
    await at(router, '/sales-invoices/11/edit');
    expect(sent).toEqual(['create', 'update 11']);
  });

  const currencyBox = () => screen.getByRole('combobox', { name: 'العملة' });
  const dollars = (extra: Record<string, unknown> = {}) => invoice(5, { partner: DOLLAR, currency: { id: 2, code: 'USD', decimal_places: 2 }, exchange_rate: '3.70000000', ...extra });

  it('a customer with no currency of its own brings the base one, on a saved draft too', async () => {
    api({ invoices: [invoice(5), { ...dollars(), id: 6 }], rates: { 2: '3.70000000' } });
    open('/sales-invoices/5/edit');
    await draftForm();
    await choose(field('العميل'), 'مؤسسة الريان');
    await waitFor(() => expect(currencyBox()).toHaveTextContent('USD'));
    await choose(field('العميل'), 'شركة النور');
    await waitFor(() => expect(currencyBox()).toHaveTextContent('ILS'));
    cleanup();
    open('/sales-invoices/6/edit');
    await draftForm();
    await choose(field('العميل'), 'شركة النور');
    await waitFor(() => expect(currencyBox()).toHaveTextContent('ILS'));
  });

  it('a new customer with no currency brings the base one in place of what the customer before it brought', async () => {
    api({ rates: { 2: '3.70000000' } });
    server.use(
      http.post('*/api/v1/partners', () => HttpResponse.json({ data: { ...NEWCOMER, currency: null } }, { status: 201 })),
      http.get('*/api/v1/partners/9', () => HttpResponse.json({ data: { ...NEWCOMER, currency: null } })),
    );
    const router = open('/sales-invoices/new');
    await choose(field('العميل'), 'مؤسسة الريان');
    await waitFor(() => expect(currencyBox()).toHaveTextContent('USD'));
    fireEvent.click(await field('العميل'));
    fireEvent.click(await screen.findByRole('option', { name: 'عميل جديد' }));
    await at(router, '/partners/new');
    fireEvent.change(await field('الرمز'), { target: { value: 'C-009' } });
    fireEvent.change(await field('الاسم'), { target: { value: 'مكتبة الأمل' } });
    fireEvent.click(button('حفظ'));
    await at(router, '/sales-invoices/new');
    await waitFor(() => expect(currencyBox()).toHaveTextContent('ILS'));
    // Its customer is known, so the typing goes on at the first line.
    await waitFor(async () => expect(await cell('البيان', 1)).toHaveFocus());
  });

  it('a save waits for the currency of the customer just chosen, and a currency chosen by hand meanwhile stays', async () => {
    const { bodies } = api({ rates: { 2: '3.70000000', 3: '5.20000000' } });
    let answer = () => {};
    server.use(
      http.get('*/api/v1/partners/2', async () => {
        await new Promise<void>((resolve) => (answer = resolve));
        return HttpResponse.json({ data: DOLLAR });
      }),
    );
    open('/sales-invoices/new');
    await fill('مؤسسة الريان');
    fireEvent.click(button('حفظ كمسودة'));
    await waitFor(() => expect(button('حفظ كمسودة')).toBeDisabled());
    expect(bodies).toEqual([]);
    answer();
    await waitFor(() => expect(bodies).toHaveLength(1));
    expect(bodies[0]).toMatchObject({ partner_id: 2, currency_id: 2, exchange_rate: '3.70' });
    cleanup();

    open('/sales-invoices/new');
    await choose(field('العميل'), 'مؤسسة الريان');
    fireEvent.keyDown(currencyBox(), { key: 'Enter' });
    fireEvent.click(await screen.findByRole('option', { name: 'JOD' }));
    await waitFor(async () => expect(await field('سعر الصرف')).toHaveValue('5.20'));
    answer();
    await act(() => new Promise((resolve) => setTimeout(resolve, 100)));
    expect(currencyBox()).toHaveTextContent('JOD');
  });

  it('a customer whose currency cannot be read is said beside the currency, and the waiting save stops there', async () => {
    const { bodies } = api();
    let answer = () => {};
    server.use(
      http.get('*/api/v1/partners/2', async () => {
        await new Promise<void>((resolve) => (answer = resolve));
        return HttpResponse.json(MISSING.body, { status: 404 });
      }),
    );
    open('/sales-invoices/new');
    await fill('مؤسسة الريان');
    fireEvent.click(button('حفظ كمسودة'));
    answer();
    await waitFor(() => expect(currencyBox()).toHaveAccessibleDescription(/تعذّرت قراءة عملة العميل/));
    expect(bodies).toEqual([]);
    // The user has seen the currency: saving again sends it.
    await waitFor(() => expect(button('حفظ كمسودة')).toBeEnabled());
    fireEvent.click(button('حفظ كمسودة'));
    await waitFor(() => expect(bodies).toHaveLength(1));
    expect(bodies[0]).toMatchObject({ currency_id: 1 });
  });

  it("a saved draft keeps its rate when the latest one moved; a new date brings that date's rate before the save", async () => {
    const { bodies } = api({ invoices: [dollars()], rates: { '2 2026-03-15': '3.75000000', '2 2026-03-20': '3.80000000' } });
    open('/sales-invoices/5/edit');
    await draftForm();
    await act(() => new Promise((resolve) => setTimeout(resolve, 100)));
    expect(await field('سعر الصرف')).toHaveValue('3.70');
    expect(screen.queryByText('تغييرات غير محفوظة')).not.toBeInTheDocument();
    cleanup();

    const again = api({ invoices: [dollars()], rates: { '2 2026-03-15': '3.70000000', '2 2026-03-20': '3.80000000' } });
    open('/sales-invoices/5/edit');
    await draftForm();
    await act(() => new Promise((resolve) => setTimeout(resolve, 100)));
    fireEvent.change(await field('تاريخ الفاتورة'), { target: { value: '20/03/2026' } });
    fireEvent.click(button('حفظ كمسودة'));
    await waitFor(() => expect(again.bodies).toHaveLength(1));
    expect(again.bodies[0]).toMatchObject({ invoice_date: '2026-03-20', exchange_rate: '3.80' });
    expect(bodies).toEqual([]);
  });

  it('a draft another user changed is shown again before it is approved, never approved unseen', async () => {
    const { sent, state } = api({ invoices: [invoice(5)] });
    open('/sales-invoices/5/edit');
    await draftForm();
    state.invoices = [invoice(5, { items: [item(1, { unit_price: '1000.0000' })] })];
    fireEvent.click(button('اعتماد'));
    expect(await screen.findByText(/غيّر مستخدم آخر هذه المسودة/)).toBeInTheDocument();
    expect(await cell('سعر الوحدة', 1)).toHaveValue('1000.00');
    expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
    expect(sent).toEqual([]);
    await waitFor(() => expect(button('اعتماد')).toBeEnabled());
    fireEvent.click(button('اعتماد'));
    await confirm('اعتماد');
    await waitFor(() => expect(sent).toEqual(['approve 5']));
  });

  it('a draft read before is not opened from memory when reading it again fails', async () => {
    const { state } = api({ invoices: [invoice(5)] });
    const router = open('/sales-invoices/5/edit');
    await draftForm();
    await act(() => router.navigate('/sales-invoices'));
    state.invoices = [];
    await act(() => router.navigate('/sales-invoices/5/edit'));
    expect(await screen.findByRole('heading', { name: 'الصفحة غير موجودة' })).toBeInTheDocument();
  });

  it('Ctrl+S in a line gives the focus back to the same cell', async () => {
    const { sent } = api({ invoices: [invoice(5)] });
    open('/sales-invoices/5/edit');
    await draftForm();
    const price = await cell('سعر الوحدة', 1);
    price.focus();
    fireEvent.change(price, { target: { value: '400' } });
    fireEvent.keyDown(price, { key: 's', ctrlKey: true });
    await waitFor(() => expect(sent).toEqual(['update 5']));
    await screen.findByText('تم حفظ المسودة');
    await waitFor(async () => expect(await cell('سعر الوحدة', 1)).toHaveFocus());
  });

  it('the back button after "عميل جديد" and a save does not bring the saved invoice back as a new one', async () => {
    api();
    const router = open('/sales-invoices/new');
    await fill();
    fireEvent.click(await field('العميل'));
    fireEvent.click(await screen.findByRole('option', { name: 'عميل جديد' }));
    await at(router, '/partners/new');
    fireEvent.change(await field('الرمز'), { target: { value: 'C-009' } });
    fireEvent.change(await field('الاسم'), { target: { value: 'مكتبة الأمل' } });
    fireEvent.click(button('حفظ'));
    await at(router, '/sales-invoices/new');
    await waitFor(async () => expect(await field('العميل')).toHaveValue('مكتبة الأمل'));
    await type(field('سعر الصرف'), '5');
    fireEvent.click(button('حفظ كمسودة'));
    await at(router, '/sales-invoices/11/edit');
    await draftForm();
    await act(() => router.navigate(-2));
    await at(router, '/sales-invoices/new');
    expect(await field('العميل')).toHaveValue('');
    expect(await cell('البيان', 1)).toHaveValue('');
    expect(screen.queryByText('تغييرات غير محفوظة')).not.toBeInTheDocument();
  });

  it('a number left half typed is sent whole, and a lone point is no quantity', async () => {
    const { bodies } = api();
    open('/sales-invoices/new');
    await fill();
    await type(cell('الكمية', 1), '.');
    fireEvent.click(button('حفظ كمسودة'));
    await waitFor(async () => expect(await cell('الكمية', 1)).toHaveAccessibleDescription('أدخل الكمية'));
    await type(cell('الكمية', 1), '.5');
    fireEvent.change(await cell('سعر الوحدة', 1), { target: { value: '7.' } });
    fireEvent.click(button('حفظ كمسودة'));
    await waitFor(() => expect(bodies).toHaveLength(1));
    expect(bodies[0]!.items[0]).toMatchObject({ quantity: '0.5', unit_price: expect.stringMatching(/^7(\.00)?$/) as string });
  });

  it("the server's word on the currency goes when another is chosen", async () => {
    api({ invoices: [invoice(5)], update: () => refused('validation_failed', 422, { currency_id: ['العملة معطَّلة'] }) });
    open('/sales-invoices/5/edit');
    await draftForm();
    fireEvent.click(button('حفظ كمسودة'));
    await waitFor(() => expect(currencyBox()).toHaveAccessibleDescription(/العملة معطَّلة/));
    await waitFor(() => expect(currencyBox()).toBeEnabled());
    fireEvent.keyDown(currencyBox(), { key: 'Enter' });
    fireEvent.click(await screen.findByRole('option', { name: 'USD' }));
    await waitFor(() => expect(currencyBox()).not.toHaveAccessibleDescription(/العملة معطَّلة/));
  });
});

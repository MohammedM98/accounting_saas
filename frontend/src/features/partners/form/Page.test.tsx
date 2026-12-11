import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeAll, describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { recordHref } from '@/features/audit-log/columns';
import type { AuditRow } from '@/features/audit-log/api';
import { meAnswers, type MeAnswer } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S3-02 Party form (docs/screens/S3.md, PK-06-P4-02) on the API of PK-06-P3-03 and P3-04 mocked as it
// answers: `GET /api/v1/partners/{id}` the party with its accounts, its balances and sides as of today
// and `has_postings`; `POST` 201 and `PUT` the party, an empty control account of a kind that is on
// filled with `receivables` or `payables`, or 422 `partner_code_taken` on `code` and
// `partner_kind_required` on `is_customer`, or 409 `partner_has_postings` when a kind's account changes
// once booked lines name the party. `GET /api/v1/accounts` lists what the pickers' filters leave. The
// server halves (the refusals themselves, another company's code) are
// backend/tests/Feature/Trade/PartnersTest.php. The screen calculates nothing: balances and sides are the API's.

beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});

type AccountRef = { id: number; code: string; name_ar: string };
type Partner = {
  id: number;
  code: string;
  name: string;
  is_customer: boolean;
  is_supplier: boolean;
  tax_number: string | null;
  phone: string | null;
  email: string | null;
  address: string | null;
  currency: { id: number; code: string } | null;
  receivable_account: AccountRef | null;
  payable_account: AccountRef | null;
  credit_limit: string | null;
  payment_terms_days: number | null;
  notes: string | null;
  is_active: boolean;
  receivable_balance: string | null;
  receivable_side: 'debit' | 'credit' | null;
  payable_balance: string | null;
  payable_side: 'debit' | 'credit' | null;
  over_limit: boolean;
  has_postings: boolean;
};

const RECEIVABLES: AccountRef = { id: 11, code: '1130', name_ar: 'الذمم المدينة' };
const EXPORT_RECEIVABLES: AccountRef = { id: 12, code: '1131', name_ar: 'ذمم عملاء التصدير' };
const PAYABLES: AccountRef = { id: 21, code: '2110', name_ar: 'الذمم الدائنة' };

const ACCOUNTS = [
  { ...RECEIVABLES, type: 'asset' },
  { ...EXPORT_RECEIVABLES, type: 'asset' },
  { ...PAYABLES, type: 'liability' },
];

const CURRENCIES = [
  { id: 1, code: 'ILS', name_ar: 'شيكل إسرائيلي', decimal_places: 2, is_base: true, is_active: true },
  { id: 2, code: 'USD', name_ar: 'دولار أمريكي', decimal_places: 2, is_base: false, is_active: true },
];

const party = (id: number, extra: Partial<Partner> = {}): Partner => ({
  id,
  code: `C-00${id}`,
  name: `عميل رقم ${id}`,
  is_customer: true,
  is_supplier: false,
  tax_number: null,
  phone: null,
  email: null,
  address: null,
  currency: null,
  receivable_account: RECEIVABLES,
  payable_account: null,
  credit_limit: null,
  payment_terms_days: null,
  notes: null,
  is_active: true,
  receivable_balance: '0.0000',
  receivable_side: null,
  payable_balance: null,
  payable_side: null,
  over_limit: false,
  has_postings: false,
  ...extra,
});

const HAS_POSTINGS = 'لا يمكن تغيير حساب الذمم بعد وجود حركات';

function api({ me = 'accountant' as MeAnswer, partners = [party(1, { name: 'شركة الأمل' })] } = {}) {
  const state = { partners: partners.map((p) => ({ ...p })) };
  const sent: { method: string; path: string; body: Record<string, unknown> }[] = [];
  const pickerSearches: URLSearchParams[] = [];
  const find = (id: unknown) => state.partners.find((p) => String(p.id) === String(id));
  const refused = (code: string, field: string, message: string) => HttpResponse.json({ message, code, errors: { [field]: [message] } }, { status: 422 });
  const account = (id: unknown) => ACCOUNTS.find((a) => a.id === id);
  const write = (row: Partner, body: Record<string, unknown>) => {
    const currency = CURRENCIES.find((c) => c.id === body.currency_id);
    const receivable = body.is_customer ? (account(body.receivable_account_id) ?? RECEIVABLES) : null;
    const payable = body.is_supplier ? (account(body.payable_account_id) ?? PAYABLES) : null;
    Object.assign(row, {
      code: body.code,
      name: body.name,
      is_customer: body.is_customer,
      is_supplier: body.is_supplier,
      tax_number: body.tax_number,
      phone: body.phone,
      email: body.email,
      address: body.address,
      currency: currency ? { id: currency.id, code: currency.code } : null,
      receivable_account: receivable && { id: receivable.id, code: receivable.code, name_ar: receivable.name_ar },
      payable_account: payable && { id: payable.id, code: payable.code, name_ar: payable.name_ar },
      credit_limit: body.is_customer ? body.credit_limit : null,
      payment_terms_days: body.payment_terms_days,
      notes: body.notes,
    });
    return row;
  };
  // The server's own checks of PK-06-P3-03, as far as these examples need them.
  const check = (body: Record<string, unknown>, self: number | null) => {
    if (!body.is_customer && !body.is_supplier) return refused('partner_kind_required', 'is_customer', 'حدد هل هو عميل أو مورد أو الاثنان');
    if (state.partners.some((p) => p.code === body.code && p.id !== self)) return refused('partner_code_taken', 'code', 'رمز العميل أو المورد مستخدم');
    return null;
  };
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json(meAnswers[me])),
    http.get('*/api/v1/currencies', () => HttpResponse.json({ data: CURRENCIES, meta: { page: 1, per_page: 100, total: CURRENCIES.length } })),
    http.get('*/api/v1/accounts', ({ request }) => {
      const q = new URL(request.url).searchParams;
      pickerSearches.push(q);
      const search = q.get('search');
      let rows = ACCOUNTS.filter((a) => !q.get('filter[type]') || a.type === q.get('filter[type]'));
      if (search) rows = rows.filter((a) => a.name_ar.includes(search) || a.code.startsWith(search));
      return HttpResponse.json({ data: rows, meta: { page: 1, per_page: 25, total: rows.length } });
    }),
    http.get('*/api/v1/partners/:id', ({ params }) => {
      const row = find(params.id);
      return row ? HttpResponse.json({ data: row }) : HttpResponse.json({ message: 'غير موجود', code: 'not_found' }, { status: 404 });
    }),
    http.post('*/api/v1/partners', async ({ request }) => {
      const body = (await request.json()) as Record<string, unknown>;
      sent.push({ method: 'POST', path: '/api/v1/partners', body });
      const no = check(body, null);
      if (no) return no;
      const row = write(party(100 + state.partners.length), body);
      state.partners.push(row);
      return HttpResponse.json({ data: row }, { status: 201 });
    }),
    http.put('*/api/v1/partners/:id', async ({ params, request }) => {
      const body = (await request.json()) as Record<string, unknown>;
      sent.push({ method: 'PUT', path: `/api/v1/partners/${String(params.id)}`, body });
      const row = find(params.id)!;
      // V-17: once booked lines name the party, a kind's account stays and the kind stays on.
      const moved = (row.is_customer && (!body.is_customer || body.receivable_account_id !== row.receivable_account?.id)) || (row.is_supplier && (!body.is_supplier || body.payable_account_id !== row.payable_account?.id));
      if (row.has_postings && moved) return HttpResponse.json({ message: HAS_POSTINGS, code: 'partner_has_postings' }, { status: 409 });
      return check(body, row.id) ?? HttpResponse.json({ data: write(row, body) });
    }),
  );
  return { state, sent, pickerSearches };
}

/** Opens `path`, after S3-01 at `from`. */
function open(path: string, { from = '/partners?kind=customer' } = {}) {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [from, path], initialIndex: 1 });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

// Every address the router goes to from now on. S3-01 adds its own status filter once it opens, so the
// address the form itself went to is the first list address after the save.
function track(router: ReturnType<typeof open>) {
  const visited: string[] = [];
  router.subscribe((state) => visited.push(state.location.pathname + state.location.search));
  return visited;
}
const firstList = (visited: string[]) => visited.find((to) => to === '/partners' || to.startsWith('/partners?'));
const label = (name: string) => new RegExp(`^${name.replace(/[()]/g, '\\$&')}`);
const input = (name: string) => screen.findByLabelText(label(name), { selector: 'input' });
const toggle = (name: string) => screen.findByRole('switch', { name: label(name) });
const type = async (name: string, value: string) => fireEvent.change(await input(name), { target: { value } });
const save = () => fireEvent.click(screen.getAllByRole('button', { name: 'حفظ' })[0]!);
const heading = (name: string) => screen.findByRole('heading', { level: 1, name });
const RECEIVABLE = 'حساب ذمم العميل';
const PAYABLE = 'حساب ذمم المورد';

describe('S3-02 Party form', () => {
  it('Given a party with the code C-001, when a second C-001 is saved, then it is refused with partner_code_taken beside the code', async () => {
    const { sent } = api();
    const router = open('/partners/new?kind=customer');
    expect(await heading('عميل جديد')).toBeInTheDocument();
    // An empty form opens on the code (part 4), with the customer kind on from the address.
    await waitFor(async () => expect(document.activeElement).toBe(await input('الرمز')));
    expect(await toggle('عميل')).toBeChecked();
    expect(await toggle('مورد')).not.toBeChecked();
    await type('الرمز', 'C-001');
    await type('الاسم', 'شركة النجاح');
    save();

    const code = await input('الرمز');
    await waitFor(() => expect(code).toHaveAttribute('aria-invalid', 'true'));
    expect(code).toHaveAccessibleDescription(expect.stringContaining('رمز العميل أو المورد مستخدم'));
    expect(await screen.findByText('لم يُحفظ الطرف: صحّح الحقول المعلَّمة ثم احفظ')).toBeInTheDocument();
    await waitFor(() => expect(document.activeElement).toBe(code));
    expect(await input('الاسم')).toHaveValue('شركة النجاح');
    // The fields of the supplier kind, which is off, go as nothing; an empty account is the server's default.
    expect(sent[0]!.body).toEqual({
      code: 'C-001',
      name: 'شركة النجاح',
      is_customer: true,
      is_supplier: false,
      tax_number: null,
      phone: null,
      email: null,
      address: null,
      currency_id: null,
      receivable_account_id: null,
      payable_account_id: null,
      credit_limit: null,
      payment_terms_days: null,
      notes: null,
    });
    expect(router.state.location.pathname).toBe('/partners/new');
  });

  it('Given both kinds switched off, when the form is saved, then it is refused with partner_kind_required beside "عميل"', async () => {
    const { sent } = api();
    open('/partners/new?kind=customer');
    await heading('عميل جديد');
    fireEvent.click(await toggle('عميل'));
    await type('الرمز', 'X-1');
    await type('الاسم', 'طرف بلا نوع');
    save();

    const customer = await toggle('عميل');
    await waitFor(() => expect(customer).toHaveAttribute('aria-invalid', 'true'));
    expect(customer).toHaveAccessibleDescription(expect.stringContaining('حدد هل هو عميل أو مورد أو الاثنان'));
    expect(sent[0]!.body).toMatchObject({ is_customer: false, is_supplier: false });
  });

  it('Given a customer with an approved invoice, when the form opens, then the receivable account is disabled, and a PUT with another receivable_account_id is refused with partner_has_postings', async () => {
    // The direct PUT with another account is the server's half (PartnersTest, V-17); the screen cannot send one.
    const { sent } = api({ partners: [party(1, { name: 'شركة الأمل', has_postings: true, receivable_balance: '1250.5000', receivable_side: 'debit' })] });
    open('/partners/1/edit');
    expect(await heading('C-001 شركة الأمل')).toBeInTheDocument();
    expect(screen.getByText('للطرف حركات مرحَّلة، فلا يتغير حساب الذمم')).toBeInTheDocument();
    const account = await input(RECEIVABLE);
    expect(account).toBeDisabled();
    expect(account).toHaveValue('الذمم المدينة');
    // The rest stays open, and a save sends the account as it is.
    await type('الهاتف', '0599000111');
    save();
    expect(await screen.findByText('حُفظ «شركة الأمل»')).toBeInTheDocument();
    expect(sent[0]).toMatchObject({ method: 'PUT', path: '/api/v1/partners/1', body: { receivable_account_id: 11, phone: '0599000111' } });
  });

  it('Given a new customer saved with an empty receivable account, when it is opened again, then its receivable account is the receivables system account', async () => {
    const { sent, state } = api();
    const router = open('/partners/new?kind=customer');
    await heading('عميل جديد');
    // An empty picker says what the server will put there.
    expect(await input(RECEIVABLE)).toHaveAttribute('placeholder', 'حساب الذمم الافتراضي');
    await type('الرمز', 'C-002');
    await type('الاسم', 'شركة الشروق');
    const visited = track(router);
    save();
    expect(await screen.findByText('أُضيف «شركة الشروق»')).toBeInTheDocument();
    expect(sent[0]!.body).toMatchObject({ receivable_account_id: null });
    // Back to the list of customers.
    await waitFor(() => expect(router.state.location.pathname).toBe('/partners'));
    expect(firstList(visited)).toBe('/partners?kind=customer');

    const saved = state.partners.find((p) => p.code === 'C-002')!;
    await router.navigate(`/partners/${saved.id}/edit`);
    expect(await heading('C-002 شركة الشروق')).toBeInTheDocument();
    expect(await input(RECEIVABLE)).toHaveValue('الذمم المدينة');
  });

  it('Given the form was opened from the partner picker of S3-06, when the new customer is saved, then S3-06 shows again with that customer chosen', async () => {
    // S3-06 is PK-07's: its route is the place, and the party goes back in the history state it reads.
    api();
    const router = open('/partners/new?kind=customer&returnTo=%2Fsales-invoices%2Fnew', { from: '/sales-invoices/new' });
    await heading('عميل جديد');
    await type('الرمز', 'C-003');
    await type('الاسم', 'مؤسسة الريان');
    save();
    await waitFor(() => expect(router.state.location.pathname).toBe('/sales-invoices/new'));
    expect(router.state.location.state).toEqual({ partner: { id: expect.any(Number), code: 'C-003', name: 'مؤسسة الريان' } });
  });

  it('a returnTo that leaves the app is ignored: the save goes back to S3-01', async () => {
    api();
    const router = open('/partners/new?kind=customer&returnTo=%2F%2Fevil.example%2Fx');
    await heading('عميل جديد');
    await type('الرمز', 'C-004');
    await type('الاسم', 'شركة الوادي');
    save();
    await waitFor(() => expect(router.state.location.pathname).toBe('/partners'));
  });

  it('"إلغاء" with a returnTo goes back to the document form with no party', async () => {
    api();
    const router = open('/partners/new?kind=customer&returnTo=%2Fsales-invoices%2Fnew', { from: '/sales-invoices/new' });
    await heading('عميل جديد');
    fireEvent.click(screen.getAllByRole('button', { name: 'إلغاء' })[0]!);
    await waitFor(() => expect(router.state.location.pathname).toBe('/sales-invoices/new'));
    expect(router.state.location.state).toBeNull();
  });

  it('turning the customer kind off hides its fields', async () => {
    api();
    open('/partners/new?kind=customer');
    await heading('عميل جديد');
    expect(await input(RECEIVABLE)).toBeInTheDocument();
    expect(await input('حد الائتمان')).toBeInTheDocument();
    expect(await input('مدة السداد')).toBeInTheDocument();
    expect(screen.queryByLabelText(label(PAYABLE))).not.toBeInTheDocument();

    fireEvent.click(await toggle('مورد'));
    expect(await input(PAYABLE)).toBeInTheDocument();
    fireEvent.click(await toggle('عميل'));
    await waitFor(() => expect(screen.queryByLabelText(label(RECEIVABLE))).not.toBeInTheDocument());
    expect(screen.queryByLabelText(label('حد الائتمان'))).not.toBeInTheDocument();
    // The payment terms stay for a supplier (part 1).
    expect(await input('مدة السداد')).toBeInTheDocument();
    expect(await input(PAYABLE)).toBeInTheDocument();
  });

  it('partner_has_postings shows at the top', async () => {
    // A line booked after the form opened: the server refuses turning the kind off, and the form keeps what was typed.
    const { state } = api({ partners: [party(1, { name: 'شركة الأمل', is_supplier: true, payable_account: PAYABLES, payable_balance: '0.0000' })] });
    open('/partners/1/edit');
    await heading('C-001 شركة الأمل');
    state.partners[0]!.has_postings = true;
    fireEvent.click(await toggle('مورد'));
    save();
    const alert = await screen.findByRole('alert');
    expect(alert).toHaveTextContent(HAS_POSTINGS);
    expect(await toggle('مورد')).not.toBeChecked();
  });

  it('the account pickers ask for final, active accounts of their type, without reserved and cash ledgers', async () => {
    const { sent, pickerSearches } = api();
    open('/partners/new?kind=customer');
    await heading('عميل جديد');
    fireEvent.change(await input(RECEIVABLE), { target: { value: 'تصدير' } });
    fireEvent.click(await screen.findByRole('option', { name: /ذمم عملاء التصدير/ }, { timeout: 3000 }));
    const asked = pickerSearches.at(-1)!;
    expect(Object.fromEntries([...asked].filter(([name]) => name.startsWith('filter')))).toEqual({
      'filter[type]': 'asset',
      'filter[postable]': '1',
      'filter[exclude_reserved]': '1',
      'filter[exclude_cash]': '1',
    });
    fireEvent.click(await toggle('مورد'));
    fireEvent.change(await input(PAYABLE), { target: { value: 'الدائنة' } });
    fireEvent.click(await screen.findByRole('option', { name: /الذمم الدائنة/ }, { timeout: 3000 }));
    expect(pickerSearches.at(-1)!.get('filter[type]')).toBe('liability');
    await type('الرمز', 'B-1');
    await type('الاسم', 'شركة الطرفين');
    save();
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0]!.body).toMatchObject({ is_customer: true, is_supplier: true, receivable_account_id: 12, payable_account_id: 21 });
  });

  it('"حفظ وإضافة آخر" empties the form and keeps the kinds', async () => {
    const { sent } = api();
    const router = open('/partners/new?kind=supplier');
    expect(await heading('مورد جديد')).toBeInTheDocument();
    await type('الرمز', 'S-1');
    await type('الاسم', 'مورد الورق');
    await type('مدة السداد', '30');
    fireEvent.click(screen.getAllByRole('button', { name: 'حفظ وإضافة آخر' })[0]!);
    expect(await screen.findByText('أُضيف «مورد الورق»')).toBeInTheDocument();
    await waitFor(async () => expect(await input('الرمز')).toHaveValue(''));
    expect(await input('الاسم')).toHaveValue('');
    expect(await toggle('مورد')).toBeChecked();
    expect(await toggle('عميل')).not.toBeChecked();
    await waitFor(async () => expect(document.activeElement).toBe(await input('الرمز')));
    expect(sent[0]!.body).toMatchObject({ is_supplier: true, payment_terms_days: 30, credit_limit: null });
    expect(router.state.location.pathname).toBe('/partners/new');
  });

  it('on edit, the strip shows the balances and sides the API gives, in the base currency', async () => {
    api({ partners: [party(1, { name: 'شركة الأمل', is_supplier: true, payable_account: PAYABLES, receivable_balance: '1250.5000', receivable_side: 'debit', payable_balance: '0.0000', payable_side: null })] });
    open('/partners/1/edit');
    await heading('C-001 شركة الأمل');
    const strip = screen.getByRole('group', { name: 'الرصيد حتى اليوم' });
    expect(within(strip).getByText('رصيد العميل')).toBeInTheDocument();
    expect(within(strip).getByText('1,250.50 ILS')).toBeInTheDocument();
    expect(within(strip).getByText('مدين')).toBeInTheDocument();
    expect(within(strip).getByText('رصيد المورد')).toBeInTheDocument();
    expect(within(strip).getByText('0.00 ILS')).toBeInTheDocument();
  });

  it('Ctrl+S saves an edit and goes back to S3-01; Escape on a changed form asks first', async () => {
    const { sent } = api();
    const router = open('/partners/1/edit');
    await heading('C-001 شركة الأمل');
    await type('الاسم', 'شركة الأمل الجديدة');
    fireEvent.keyDown(await input('الاسم'), { key: 'Escape' });
    expect(await screen.findByRole('alertdialog')).toBeInTheDocument();
    fireEvent.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'إلغاء' }));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
    const visited = track(router);
    fireEvent.keyDown(await input('الاسم'), { key: 's', ctrlKey: true });
    expect(await screen.findByText('حُفظ «شركة الأمل الجديدة»')).toBeInTheDocument();
    expect(sent[0]).toMatchObject({ method: 'PUT', body: { name: 'شركة الأمل الجديدة', is_customer: true, receivable_account_id: 11 } });
    await waitFor(() => expect(router.state.location.pathname).toBe('/partners'));
    expect(firstList(visited)).toBe('/partners?kind=customer');
  });

  it('another company\'s party answers 404: the error page in place of the form', async () => {
    api();
    open('/partners/99/edit');
    expect(await screen.findByRole('heading', { name: 'الصفحة غير موجودة' })).toBeInTheDocument();
  });

  it('payment terms typed in Arabic-Indic digits are sent as a number', async () => {
    const { sent } = api();
    open('/partners/new?kind=customer');
    await heading('عميل جديد');
    await type('الرمز', 'C-005');
    await type('الاسم', 'شركة الندى');
    await type('مدة السداد', '٣٠');
    save();
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0]!.body).toMatchObject({ payment_terms_days: 30 });
  });

  it('a hidden payment terms field never blocks the save: both kinds off is said beside "عميل"', async () => {
    const { sent } = api();
    open('/partners/new?kind=customer');
    await heading('عميل جديد');
    await type('الرمز', 'X-2');
    await type('الاسم', 'طرف آخر');
    await type('مدة السداد', '400');
    fireEvent.click(await toggle('عميل'));
    save();
    const customer = await toggle('عميل');
    await waitFor(() => expect(customer).toHaveAttribute('aria-invalid', 'true'));
    expect(sent[0]!.body).toMatchObject({ is_customer: false, is_supplier: false, payment_terms_days: null });
  });

  it('an edit opened from the suppliers list goes back there, for a party of both kinds', async () => {
    api({ partners: [party(2, { name: 'شركة الأمل', is_supplier: true, payable_account: PAYABLES, payable_balance: '0.0000' })] });
    const router = open('/partners/2/edit', { from: '/partners?kind=supplier' });
    await heading('C-002 شركة الأمل');
    await type('الاسم', 'شركة الأمل للتجارة');
    const visited = track(router);
    save();
    await waitFor(() => expect(router.state.location.pathname).toBe('/partners'));
    expect(firstList(visited)).toBe('/partners?kind=supplier');
  });

  it('a party whose proposed currency is the base currency shows "عملة الأساس"', async () => {
    const { sent } = api({ partners: [party(1, { name: 'شركة الأمل', currency: { id: 1, code: 'ILS' } })] });
    open('/partners/1/edit');
    await heading('C-001 شركة الأمل');
    expect(await screen.findByRole('combobox', { name: label('العملة المقترحة') })).toHaveTextContent('عملة الأساس (ILS)');
    save();
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0]!.body).toMatchObject({ currency_id: null });
  });

  it('a customer with booked lines made a supplier keeps its receivable account and picks its payable one', async () => {
    api({ partners: [party(1, { name: 'شركة الأمل', has_postings: true })] });
    open('/partners/1/edit');
    await heading('C-001 شركة الأمل');
    fireEvent.click(await toggle('مورد'));
    expect(await input(RECEIVABLE)).toBeDisabled();
    expect(await input(PAYABLE)).toBeEnabled();
  });

  it('the audit log links a party to its form for partners.manage', () => {
    const row = { auditable_type: 'partners', auditable_id: 7, label: 'C-007 شركة', event: 'updated' } as unknown as AuditRow;
    expect(recordHref(row, (ability) => ability === 'partners.manage')).toBe('/partners/7/edit');
    expect(recordHref(row, () => false)).toBeUndefined();
  });
});

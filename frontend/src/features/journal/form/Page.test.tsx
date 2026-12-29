import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse, type JsonBodyType } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeAll, describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { meAnswers } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S2-06 Journal entry form, part 1 (docs/screens/S2.md, PK-05-P4-02) on the API of PK-05-P3-05 and P3-06
// mocked as it answers (decisions 118, 119): `POST`, `GET`, `PUT`, `DELETE /api/v1/journal-entries`, the
// post route, and `POST …/preview`, which the posting confirmation reads for its numbers. A posted entry
// answers `PUT` with 409 `entry_not_draft`; a locked period answers 409 `period_locked` on `entry_date`; an
// unbalanced draft is saved and its post answers 422 `entry_unbalanced` on `lines`. The screen calculates
// nothing: the confirmation's total, period and line count are the preview's.

beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});

const ILS = { id: 1, code: 'ILS', name_ar: 'شيكل', decimal_places: 2, is_base: true };
const ACCOUNTS = [
  { id: 11, code: '1101', name_ar: 'الصندوق الرئيسي', currency: null, is_group: false, is_active: true, is_control: false, type: 'asset' },
  { id: 41, code: '4101', name_ar: 'المبيعات', currency: null, is_group: false, is_active: true, is_control: false, type: 'revenue' },
  // Its currency, USD, is switched off: not among the active currencies.
  { id: 12, code: '1102', name_ar: 'صندوق الدولار', currency: { id: 2, code: 'USD' }, is_group: false, is_active: true, is_control: false, type: 'asset' },
];
const YEAR = { id: 7, name: '2026', start_date: '2026-01-01', end_date: '2026-12-31', status: 'open', closed_at: null, closed_by: null, closing_entry: null };

type Line = { debit: string | null; credit: string | null; account_id: number; currency_id: number; description: string | null; exchange_rate: string | null; cost_center_id: number | null };
type Body = { entry_date: string; branch_id: number | null; description: string; reference: string | null; lines: Line[] };

const line = (no: number, account: (typeof ACCOUNTS)[number], debit: string | null, credit: string | null) => ({
  line_no: no,
  account: { id: account.id, code: account.code, name_ar: account.name_ar, is_control: false },
  cost_center: null,
  description: null,
  currency: { id: 1, code: 'ILS', decimal_places: 2 },
  exchange_rate: '1.00000000',
  debit,
  credit,
  base_debit: '0.0000',
  base_credit: '0.0000',
});

const entry = (id: number, extra: Record<string, unknown> = {}) => ({
  id,
  number: null,
  entry_date: '2026-03-15',
  type: 'manual',
  status: 'draft',
  description: 'إثبات مبيعات نقدية',
  reference: null,
  branch: { id: 1, name: 'الفرع الرئيسي' },
  period: null,
  fiscal_year: null,
  source_type: null,
  source_id: null,
  source_number: null,
  reversal_of: null,
  reversed_by: null,
  total_debit: null,
  total_credit: null,
  created_by: { id: 1, name: 'سامر خليل' },
  posted_by: null,
  posted_at: null,
  can: { update: true, post: true, reverse: false, delete: true },
  lines: [line(1, ACCOUNTS[0]!, '1500.0000', null), line(2, ACCOUNTS[1]!, null, '1500.0000')],
  ...extra,
});

type Answer = { status: number; body: JsonBodyType };

function api({ me = meAnswers.owner as JsonBodyType, entries = [] as ReturnType<typeof entry>[], save, post }: { me?: JsonBodyType; entries?: ReturnType<typeof entry>[]; save?: Answer; post?: Answer } = {}) {
  const sent: string[] = [];
  const bodies: Body[] = [];
  const state = { entries: [...entries] };
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json(me)),
    http.get('*/api/v1/fiscal-years', () => HttpResponse.json({ data: [YEAR], meta: { page: 1, per_page: 100, total: 1, next_year: { name: '', start_date: '', end_date: '' } } })),
    http.get('*/api/v1/branches', () => HttpResponse.json({ data: [{ id: 1, code: '01', name: 'الفرع الرئيسي', address: null, phone: null, is_default: true, is_active: true }], meta: { page: 1, per_page: 100, total: 1 } })),
    http.get('*/api/v1/currencies', () => HttpResponse.json({ data: [ILS], meta: { page: 1, per_page: 100, total: 1 } })),
    http.get('*/api/v1/accounts', ({ request }) => {
      const search = new URL(request.url).searchParams.get('search') ?? '';
      const rows = ACCOUNTS.filter((a) => !search || a.code.includes(search) || a.name_ar.includes(search));
      return HttpResponse.json({ data: rows, meta: { page: 1, per_page: 25, total: rows.length } });
    }),
    http.get('*/api/v1/journal-entries', () => HttpResponse.json({ data: [], meta: { page: 1, per_page: 25, total: 0, currency_code: 'ILS' } })),
    http.post('*/api/v1/journal-entries/preview', () =>
      HttpResponse.json({
        data: {
          lines: [
            { line_no: 1, base_debit: '1500.0000', base_credit: '0.0000' },
            { line_no: 2, base_debit: '0.0000', base_credit: '1500.0000' },
          ],
          total_debit: '1500.0000',
          total_credit: '1500.0000',
          difference: '0.0000',
          rounding_line: null,
          balanced: true,
          period: { id: 3, name: 'آذار 2026' },
        },
      }),
    ),
    http.post('*/api/v1/journal-entries/:id/post', ({ params }) => {
      sent.push(`post ${String(params.id)}`);
      if (post) return HttpResponse.json(post.body, { status: post.status });
      return HttpResponse.json({ data: entry(Number(params.id), { status: 'posted', number: 'JV-2026-00001' }) });
    }),
    http.post('*/api/v1/journal-entries', async ({ request }) => {
      const body = (await request.json()) as Body;
      sent.push('create');
      bodies.push(body);
      if (save) return HttpResponse.json(save.body, { status: save.status });
      const saved = entry(11, { description: body.description, entry_date: body.entry_date });
      state.entries.push(saved);
      return HttpResponse.json({ data: saved }, { status: 201 });
    }),
    http.get('*/api/v1/journal-entries/:id', ({ params }) => {
      const found = state.entries.find((e) => String(e.id) === params.id);
      return found ? HttpResponse.json({ data: found }) : HttpResponse.json({ message: 'غير موجود', code: 'not_found' }, { status: 404 });
    }),
    http.put('*/api/v1/journal-entries/:id', async ({ params, request }) => {
      sent.push(`update ${String(params.id)}`);
      bodies.push((await request.json()) as Body);
      if (save) return HttpResponse.json(save.body, { status: save.status });
      return HttpResponse.json({ data: state.entries.find((e) => String(e.id) === params.id) });
    }),
    http.delete('*/api/v1/journal-entries/:id', ({ params }) => {
      sent.push(`delete ${String(params.id)}`);
      return HttpResponse.json({ data: { id: Number(params.id), deleted: true } });
    }),
  );
  return { sent, bodies };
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

const cell = (header: string, n: number) => screen.findByRole(header === 'الحساب' ? 'combobox' : 'textbox', { name: `${header}، السطر ${n}` });
const field = (name: string) => screen.findByLabelText(new RegExp(`^${name}`), { selector: 'input' });
const button = (name: string) => screen.getAllByRole('button', { name })[0]!;
/** The edit route's form, once it has read the entry afresh: its title and its "ترحيل" together. */
const editForm = () =>
  waitFor(() => {
    expect(screen.getByRole('heading', { level: 1, name: 'قيد يومية' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'ترحيل' })).toBeInTheDocument();
  });

async function pick(n: number, name: string) {
  const box = await cell('الحساب', n);
  fireEvent.change(box, { target: { value: name } });
  fireEvent.click(await screen.findByRole('option', { name: new RegExp(name) }, { timeout: 3000 }));
}
async function amount(header: 'مدين' | 'دائن', n: number, value: string) {
  const box = await cell(header, n);
  fireEvent.change(box, { target: { value } });
  fireEvent.blur(box);
}
/** A new entry of two lines: debit 100.00 to the cash box, credit 90.00 to sales. */
async function fillUnbalanced() {
  fireEvent.change(await field('البيان'), { target: { value: 'مبيعات نقدية' } });
  await pick(1, 'الصندوق');
  await amount('مدين', 1, '100');
  await pick(2, 'المبيعات');
  await amount('دائن', 2, '90');
}

describe('S2-06 Journal entry form, part 1', () => {
  it('saves an unbalanced draft and refuses to post it', async () => {
    const { sent, bodies } = api({ post: { status: 422, body: { message: 'القيد غير متوازن: مجموع المدين لا يساوي مجموع الدائن', code: 'entry_unbalanced', errors: { lines: ['القيد غير متوازن: مجموع المدين لا يساوي مجموع الدائن'] } } } });
    const router = open('/journal-entries/new');
    expect(await screen.findByRole('heading', { level: 1, name: 'قيد يومية جديد' })).toBeInTheDocument();
    await fillUnbalanced();
    expect(screen.getByText('تغييرات غير محفوظة')).toBeInTheDocument();
    fireEvent.click(button('حفظ كمسودة'));
    await waitFor(() => expect(router.state.location.pathname).toBe('/journal-entries/11/edit'));
    expect(await screen.findByText('تم حفظ المسودة')).toBeInTheDocument();
    // The edit route reads the saved entry afresh before it shows the form.
    await editForm();
    // The lines in their order, each side an amount or nothing, the base currency on each (part 5).
    // The owner has no branch of their own and the shell none chosen: no branch (part 2).
    expect(bodies[0]).toMatchObject({ description: 'مبيعات نقدية', branch_id: null, reference: null });
    expect(bodies[0]!.lines).toEqual([
      { account_id: 11, partner_id: null, cost_center_id: null, description: null, currency_id: 1, exchange_rate: null, debit: '100.00', credit: null },
      { account_id: 41, partner_id: null, cost_center_id: null, description: null, currency_id: 1, exchange_rate: null, debit: null, credit: '90.00' },
    ]);
    expect(await screen.findByRole('heading', { level: 1, name: 'قيد يومية' })).toBeInTheDocument();
    expect(screen.queryByText('تغييرات غير محفوظة')).not.toBeInTheDocument();

    fireEvent.click(button('ترحيل'));
    const dialog = await screen.findByRole('alertdialog');
    fireEvent.click(within(dialog).getByRole('button', { name: 'ترحيل' }));
    expect(await screen.findByText('القيد غير متوازن: مجموع المدين لا يساوي مجموع الدائن')).toBeInTheDocument();
    expect(sent).toEqual(['create', 'post 11']);
    expect(router.state.location.pathname).toBe('/journal-entries/11/edit');
    expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
  });

  it('"ترحيل" on a new entry saves it, opens its edit route with the confirmation, and a reload does not ask again', async () => {
    const { sent } = api();
    const router = open('/journal-entries/new');
    await fillUnbalanced();
    fireEvent.click(button('ترحيل'));
    expect(await screen.findByRole('alertdialog')).toBeInTheDocument();
    expect(sent).toEqual(['create']);
    expect(router.state.location.pathname).toBe('/journal-entries/11/edit');
    fireEvent.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'إلغاء' }));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
    // A reload: the same history entry, with the state it keeps, opens without the confirmation.
    const { pathname, state } = router.state.location;
    cleanup();
    open({ pathname, state });
    await screen.findByRole('button', { name: 'ترحيل' });
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
  });

  it('period_locked shows beside the date', async () => {
    const message = 'الفترة مقفلة، لا تقبل قيوداً';
    api({ save: { status: 409, body: { message, code: 'period_locked', errors: { entry_date: [message] } } } });
    const router = open('/journal-entries/new');
    const date = await field('التاريخ');
    fireEvent.change(date, { target: { value: '15/03/2026' } });
    await fillUnbalanced();
    fireEvent.click(button('حفظ كمسودة'));
    await waitFor(() => expect(date).toHaveAccessibleDescription(message));
    expect(date).toHaveAttribute('aria-invalid', 'true');
    // What was typed stays; the route stays the new entry's.
    expect(date).toHaveValue('15/03/2026');
    expect(await field('البيان')).toHaveValue('مبيعات نقدية');
    expect(router.state.location.pathname).toBe('/journal-entries/new');
  });

  it('posting opens S2-07 with JV-2026-00001', async () => {
    const { sent } = api({ entries: [entry(5)] });
    const router = open('/journal-entries/5/edit');
    fireEvent.click(await screen.findByRole('button', { name: 'ترحيل' }));
    const dialog = await screen.findByRole('alertdialog');
    // The sentence of part 3, with the preview's period, total and line count.
    await waitFor(() =>
      expect(dialog).toHaveTextContent('سيُرحَّل القيد بتاريخ 15/03/2026 في فترة «آذار 2026»، بمجموع مدين ودائن 1,500.00 بعملة الأساس في 2 سطر، ويأخذ رقماً من سلسلة JV. لا يُعدَّل القيد بعد الترحيل، ويمكن عكسه بقيد جديد.'),
    );
    // The focus starts on "إلغاء".
    expect(within(dialog).getByRole('button', { name: 'إلغاء' })).toHaveFocus();
    fireEvent.click(within(dialog).getByRole('button', { name: 'ترحيل' }));
    await waitFor(() => expect(router.state.location.pathname).toBe('/journal-entries/5'));
    expect(await screen.findByText('تم ترحيل القيد JV-2026-00001')).toBeInTheDocument();
    // An unchanged draft is not saved again before it is posted.
    expect(sent).toEqual(['post 5']);
  });

  it("a booked entry's edit route opens S2-07", async () => {
    api({ entries: [entry(5, { status: 'posted', number: 'JV-2026-00001' })] });
    const router = open('/journal-entries/5/edit');
    await waitFor(() => expect(router.state.location.pathname).toBe('/journal-entries/5'));
  });

  it('data entry gets the 403 page', async () => {
    const { sent } = api({ me: meAnswers.data_entry });
    open('/journal-entries/new');
    expect(await screen.findByRole('heading', { name: /لا تملك صلاحية/ })).toBeInTheDocument();
    expect(sent).toEqual([]);
  });

  it('a changed draft saves with PUT before it is posted', async () => {
    const { sent, bodies } = api({ entries: [entry(5)] });
    open('/journal-entries/5/edit');
    fireEvent.change(await field('المرجع'), { target: { value: 'INV-77' } });
    fireEvent.click(button('ترحيل'));
    const dialog = await screen.findByRole('alertdialog');
    expect(sent).toEqual(['update 5']);
    expect(bodies[0]).toMatchObject({ reference: 'INV-77', entry_date: '2026-03-15', description: 'إثبات مبيعات نقدية' });
    expect(bodies[0]!.lines[0]).toEqual({ account_id: 11, partner_id: null, cost_center_id: null, description: null, currency_id: 1, exchange_rate: '1.00000000', debit: '1500.0000', credit: null });
    fireEvent.click(within(dialog).getByRole('button', { name: 'إلغاء' }));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
  });

  it('a failed save keeps the values and shows each line error beside its line and the rest at the top', async () => {
    const errors = { 'lines.1.account_id': ['الحساب غير نشط'], lines: ['القيد يحتاج سطرين على الأقل'] };
    const { sent } = api({ save: { status: 422, body: { message: 'تحقق من الحقول', code: 'validation_failed', errors } } });
    open('/journal-entries/new');
    await fillUnbalanced();
    fireEvent.click(button('حفظ كمسودة'));
    await waitFor(() => expect(sent).toEqual(['create']));
    expect(await cell('الحساب', 2)).toHaveAccessibleDescription('الحساب غير نشط');
    expect(await screen.findByText('القيد يحتاج سطرين على الأقل')).toBeInTheDocument();
    expect(await cell('دائن', 2)).toHaveValue('90.00');
  });

  it('deletes the draft after a confirmation and opens S2-05', async () => {
    const { sent } = api({ entries: [entry(5)] });
    const router = open('/journal-entries/5/edit');
    fireEvent.pointerDown(await screen.findByRole('button', { name: 'المزيد' }), { button: 0, ctrlKey: false });
    fireEvent.click(await screen.findByRole('menuitem', { name: 'حذف المسودة' }));
    const dialog = await screen.findByRole('alertdialog');
    fireEvent.click(within(dialog).getByRole('button', { name: 'حذف المسودة' }));
    await waitFor(() => expect(router.state.location.pathname).toBe('/journal-entries'));
    expect(sent).toEqual(['delete 5']);
  });

  it('a double click on "حفظ كمسودة" sends one draft', async () => {
    const { sent } = api();
    const router = open('/journal-entries/new');
    await fillUnbalanced();
    fireEvent.click(button('حفظ كمسودة'));
    fireEvent.click(button('حفظ كمسودة'));
    await waitFor(() => expect(router.state.location.pathname).toBe('/journal-entries/11/edit'));
    await editForm();
    expect(sent).toEqual(['create']);
  });

  it("a line on an account whose currency is switched off is sent in the account's currency", async () => {
    const { bodies } = api();
    open('/journal-entries/new');
    fireEvent.change(await field('البيان'), { target: { value: 'إيداع دولار' } });
    await pick(1, 'صندوق الدولار');
    await amount('مدين', 1, '10');
    fireEvent.click(button('حفظ كمسودة'));
    await waitFor(() => expect(bodies).toHaveLength(1));
    expect(bodies[0]!.lines[0]).toMatchObject({ account_id: 12, currency_id: 2, exchange_rate: null });
  });

  it('a changed form asks before leaving, and a new entry opens on two empty lines with the focus on the date', async () => {
    const { sent } = api();
    const router = open('/journal-entries/new', ['/journal-entries']);
    const date = await field('التاريخ');
    await waitFor(() => expect(date).toHaveFocus());
    expect(await cell('الحساب', 2)).toHaveValue('');
    expect(screen.queryByRole('combobox', { name: 'الحساب، السطر 3' })).not.toBeInTheDocument();
    fireEvent.change(await field('البيان'), { target: { value: 'مسودة' } });
    void router.navigate(-1);
    const dialog = await screen.findByRole('alertdialog');
    expect(dialog).toHaveTextContent('لديك تغييرات غير محفوظة');
    // The form's shortcuts stay the form's: Ctrl+S in the dialog saves nothing.
    fireEvent.keyDown(within(dialog).getByRole('button', { name: 'إلغاء' }), { key: 's', ctrlKey: true });
    fireEvent.click(within(dialog).getByRole('button', { name: 'إلغاء' }));
    expect(router.state.location.pathname).toBe('/journal-entries/new');
    // A save would answer within the resolver's and the mock's few ticks.
    await new Promise((resolve) => setTimeout(resolve, 100));
    expect(sent).toEqual([]);
  });
});

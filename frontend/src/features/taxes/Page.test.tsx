import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeAll, describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { slowQuestion } from '@/test/closing';
import { meAnswers, type MeAnswer } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S3-03 Taxes (docs/screens/S3.md, PK-06-P4-03), on the API of PK-06-P3-02 mocked as it answers
// (decision 139): `GET /api/v1/taxes` searches, filters by status and sorts, each row with its two
// accounts, `in_use` and the two default flags; the writes answer the tax, or 422 `tax_rate_invalid`,
// `tax_account_invalid` and `validation_failed` on `is_default`, or 409 `has_history`. The rate is the
// API's four-place string, shown as it comes. The server half of each example is
// backend/tests/Feature/Accounting/TaxesTest.php.

beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});

type Ref = { id: number; code: string; name_ar: string };
type Tax = {
  id: number;
  code: string;
  name: string;
  rate: string;
  sales_account: Ref;
  purchase_account: Ref;
  is_active: boolean;
  is_default_sales: boolean;
  is_default_purchase: boolean;
  in_use: boolean;
};
type Account = Ref & { type: string; system_key: string | null };

const OUTPUT: Account = { id: 21, code: '2104', name_ar: 'ضريبة المخرجات', type: 'liability', system_key: 'vat_output' };
const SALARIES: Account = { id: 22, code: '2105', name_ar: 'رواتب مستحقة', type: 'liability', system_key: null };
const INPUT: Account = { id: 11, code: '1105', name_ar: 'ضريبة المدخلات', type: 'asset', system_key: 'vat_input' };
const ref = ({ id, code, name_ar }: Account): Ref => ({ id, code, name_ar });

const VAT16: Tax = {
  id: 1,
  code: 'VAT16',
  name: 'ضريبة القيمة المضافة',
  rate: '16.0000',
  sales_account: ref(OUTPUT),
  purchase_account: ref(INPUT),
  is_active: true,
  is_default_sales: true,
  is_default_purchase: true,
  in_use: false,
};
const VAT0: Tax = { ...VAT16, id: 2, code: 'VAT0', name: 'معفاة', rate: '0.0000', is_default_sales: false, is_default_purchase: false };

const invalid = (code: string, field: string, message: string) => HttpResponse.json({ message, code, errors: { [field]: [message] } }, { status: 422 });

function api(taxes: Tax[], { me = 'owner' as MeAnswer, history = [] as number[] } = {}) {
  const state = { taxes: taxes.map((tax) => ({ ...tax })) };
  const sent: string[] = [];
  const bodies: Record<string, unknown>[] = [];
  const reads: URLSearchParams[] = [];
  const pickers: URLSearchParams[] = [];
  const find = (id: unknown) => state.taxes.find((tax) => String(tax.id) === id)!;
  const accountOf = (id: unknown) => [OUTPUT, SALARIES, INPUT].find((account) => account.id === Number(id))!;
  const write = (row: Tax, body: Record<string, unknown>) =>
    Object.assign(row, { code: body.code, name: body.name, rate: Number(body.rate).toFixed(4), sales_account: ref(accountOf(body.sales_account_id)), purchase_account: ref(accountOf(body.purchase_account_id)) });
  const refused = (body: Record<string, unknown>) => {
    if (!/^\d{1,3}(\.\d{1,4})?$/.test(String(body.rate)) || Number(body.rate) > 100) return invalid('tax_rate_invalid', 'rate', 'نسبة الضريبة بين 0 و100');
    if (accountOf(body.sales_account_id)?.type !== 'liability') return invalid('tax_account_invalid', 'sales_account_id', 'حساب الضريبة يجب أن يكون حساباً فرعياً نشطاً من النوع الصحيح');
    return null;
  };
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json(meAnswers[me])),
    http.get('*/api/v1/taxes', ({ request }) => {
      const q = new URL(request.url).searchParams;
      reads.push(q);
      let rows = state.taxes;
      const search = q.get('search');
      if (search) rows = rows.filter((tax) => tax.name.includes(search) || tax.code.includes(search));
      if (q.get('filter[is_active]')) rows = rows.filter((tax) => tax.is_active === (q.get('filter[is_active]') === '1'));
      return HttpResponse.json({ data: rows, meta: { page: 1, per_page: 25, total: rows.length } });
    }),
    http.get('*/api/v1/accounts', ({ request }) => {
      const q = new URL(request.url).searchParams;
      pickers.push(q);
      const rows = [OUTPUT, SALARIES, INPUT].filter((account) => account.type === q.get('filter[type]') && (!q.get('search') || account.name_ar.includes(q.get('search')!) || account.code.includes(q.get('search')!)));
      return HttpResponse.json({ data: rows, meta: { page: 1, per_page: 25, total: rows.length } });
    }),
    http.post('*/api/v1/taxes', async ({ request }) => {
      const body = (await request.json()) as Record<string, unknown>;
      sent.push(`create ${String(body.code)}`);
      bodies.push(body);
      const refusal = refused(body);
      if (refusal) return refusal;
      const row = write({ ...VAT0, id: state.taxes.length + 1 }, body);
      state.taxes.push(row);
      return HttpResponse.json({ data: row }, { status: 201 });
    }),
    http.put('*/api/v1/taxes/:id', async ({ params, request }) => {
      const row = find(params.id);
      const body = (await request.json()) as Record<string, unknown>;
      sent.push(`update ${row.id}`);
      bodies.push(body);
      return refused(body) ?? HttpResponse.json({ data: write(row, body) });
    }),
    http.post('*/api/v1/taxes/:id/deactivate', ({ params }) => {
      const row = find(params.id);
      sent.push(`deactivate ${row.id}`);
      if (row.is_default_sales || row.is_default_purchase) return invalid('validation_failed', 'is_default', 'غيّر الضريبة الافتراضية في الإعدادات أولاً');
      row.is_active = false;
      return HttpResponse.json({ data: row });
    }),
    http.post('*/api/v1/taxes/:id/activate', ({ params }) => {
      const row = find(params.id);
      sent.push(`activate ${row.id}`);
      row.is_active = true;
      return HttpResponse.json({ data: row });
    }),
    http.delete('*/api/v1/taxes/:id', ({ params }) => {
      const row = find(params.id);
      sent.push(`delete ${row.id}`);
      if (history.includes(row.id)) return HttpResponse.json({ message: 'لا يمكن حذف هذا السجل لأن له حركات', code: 'has_history' }, { status: 409 });
      state.taxes = state.taxes.filter((tax) => tax !== row);
      return HttpResponse.json({ data: { deleted: true } });
    }),
  );
  return { state, sent, bodies, reads, pickers };
}

function open(path = '/taxes') {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

const table = () => screen.findByRole('table', { name: 'الضرائب' });
const bodyRows = (t: HTMLElement) => within(t).getAllByRole('row').filter((row) => row.closest('tbody'));
const rowOf = async (code: string) => (await waitFor(async () => bodyRows(await table()).find((row) => row.textContent?.includes(code))!))!;
const openMenu = (row: HTMLElement) => {
  fireEvent.pointerDown(within(row).getByRole('button', { name: /^إجراءات/ }), { button: 0, ctrlKey: false });
  return screen.findByRole('menu');
};
const choose = async (code: string, item: string) => fireEvent.click(within(await openMenu(await rowOf(code))).getByRole('menuitem', { name: item }));

describe('S3-03 Taxes', () => {
  it('Given the seeded VAT16, when the list opens, then it shows 16.0000% on vat_output and vat_input with both default badges', async () => {
    const { reads } = api([VAT16]);
    open();
    const row = await rowOf('VAT16');
    expect(within(row).getByText('16.0000%')).toBeInTheDocument();
    expect(within(row).getByText('ضريبة المخرجات')).toBeInTheDocument();
    expect(within(row).getByText('ضريبة المدخلات')).toBeInTheDocument();
    // The owner holds settings.manage: each badge links to the defaults tab of S1-12.
    for (const badge of ['افتراضية للمبيعات', 'افتراضية للمشتريات']) {
      expect(within(row).getByText(badge).closest('a')).toHaveAttribute('href', '/settings/defaults');
    }
    // The list opens on "نشط", by code (part 6).
    const first = reads.at(-1)!;
    expect(first.get('filter[is_active]')).toBe('1');
    expect(first.get('sort')).toBe('code');
  });

  it('Given a rate of 100.0001, when the tax is saved, then it is refused with tax_rate_invalid beside the rate', async () => {
    const { sent } = api([VAT16]);
    open();
    await choose('VAT16', 'تعديل');
    const dialog = await screen.findByRole('dialog', { name: 'تعديل ضريبة' });
    const rate = within(dialog).getByLabelText(/النسبة/);
    expect(rate).toHaveValue('16.0000');
    expect(rate).toHaveAttribute('dir', 'ltr');
    expect(rate).toHaveAttribute('inputmode', 'decimal');
    fireEvent.change(rate, { target: { value: '100.0001' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));
    await waitFor(() => expect(within(dialog).getByLabelText(/النسبة/)).toHaveAccessibleDescription(/نسبة الضريبة بين 0 و100/));
    expect(sent).toEqual(['update 1']);
  });

  it('Given a revenue account chosen as the sales account by a direct POST, when it is sent, then it is refused with tax_account_invalid', async () => {
    // The picker lists liability accounts only; the server's refusal still shows beside it.
    const { sent, bodies } = api([VAT16]);
    open();
    fireEvent.click(await screen.findByRole('button', { name: 'ضريبة جديدة' }));
    const dialog = await screen.findByRole('dialog', { name: 'ضريبة جديدة' });
    fireEvent.change(within(dialog).getByLabelText(/الرمز/), { target: { value: 'VAT10' } });
    fireEvent.change(within(dialog).getByLabelText(/الاسم/), { target: { value: 'ضريبة مخفضة' } });
    fireEvent.change(within(dialog).getByLabelText(/النسبة/), { target: { value: '10' } });
    // The two accounts open on vat_output and vat_input (part 2's defaults).
    await waitFor(() => expect(within(dialog).getByDisplayValue(/ضريبة المخرجات/)).toBeInTheDocument());
    expect(within(dialog).getByDisplayValue(/ضريبة المدخلات/)).toBeInTheDocument();
    // A direct POST naming a revenue account: here the server is made to refuse the sales account.
    server.use(http.post('*/api/v1/taxes', () => invalid('tax_account_invalid', 'sales_account_id', 'حساب الضريبة يجب أن يكون حساباً فرعياً نشطاً من النوع الصحيح')));
    fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));
    expect(await within(dialog).findByText('حساب الضريبة يجب أن يكون حساباً فرعياً نشطاً من النوع الصحيح')).toBeInTheDocument();
    expect(sent).toEqual([]);
    expect(bodies).toEqual([]);
  });

  it('Given VAT16 on an approved invoice line, when it is deleted, then it is refused with has_history; when its rate is changed to 17, then the approved line still holds 16.0000', async () => {
    // The list was read before the invoice was approved, so "حذف" is still offered; the server refuses it.
    const { sent, bodies, state } = api([{ ...VAT16, is_default_sales: false, is_default_purchase: false }], { history: [1] });
    open();
    await choose('VAT16', 'حذف');
    const ask = await screen.findByRole('alertdialog');
    state.taxes[0]!.in_use = true;
    fireEvent.click(within(ask).getByRole('button', { name: 'حذف' }));
    expect(await within(ask).findByText('لا يمكن حذف هذا السجل لأن له حركات')).toBeInTheDocument();
    fireEvent.click(within(ask).getByRole('button', { name: 'إلغاء' }));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());

    // The list read again after the refusal: now used, the tax has no "حذف", and the rate's edit says
    // that approved invoices keep theirs.
    await waitFor(async () => {
      const menu = await openMenu(await rowOf('VAT16'));
      try {
        expect(within(menu).queryByRole('menuitem', { name: 'حذف' })).toBeNull();
      } finally {
        fireEvent.keyDown(menu, { key: 'Escape' });
      }
    });
    await waitFor(() => expect(screen.queryByRole('menu')).toBeNull());
    await choose('VAT16', 'تعديل');
    const dialog = await screen.findByRole('dialog', { name: 'تعديل ضريبة' });
    const line = 'الفواتير المعتمدة تحتفظ بنسبتها، والتغيير يسري على الفواتير الجديدة والمسودات عند حفظها';
    expect(within(dialog).queryByText(line)).toBeNull();
    fireEvent.change(within(dialog).getByLabelText(/النسبة/), { target: { value: '17' } });
    expect(await within(dialog).findByText(line)).toBeInTheDocument();
    fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(sent).toEqual(['delete 1', 'update 1']);
    expect(bodies[0]).toEqual({ code: 'VAT16', name: 'ضريبة القيمة المضافة', rate: '17', sales_account_id: 21, purchase_account_id: 11 });
    // The approved line keeping 16.0000 is the server's half (TaxesTest.php, the same example): the
    // screen sends the new rate as typed and shows no invoice line.
  });

  it('Given a data-entry user, when they open /taxes, then the 403 page shows (refused)', async () => {
    const { reads } = api([VAT16], { me: 'data_entry' });
    open();
    expect(await screen.findByRole('heading', { name: /لا تملك صلاحية/ })).toBeInTheDocument();
    expect(reads).toEqual([]);
  });

  it('a cancelled question keeps its words while it closes and gives the focus back to its own row', async () => {
    api([VAT16, VAT0]);
    open();
    const cancel = slowQuestion();
    await choose('VAT0', 'حذف');
    await cancel('معفاة');
    await waitFor(async () => expect(await rowOf('VAT0')).toHaveFocus());
  });

  it('after a delete the row leaves and the focus goes to the first row left', async () => {
    api([VAT16, VAT0]);
    open();
    await choose('VAT0', 'حذف');
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'حذف' }));
    await waitFor(async () => expect(bodyRows(await table())).toHaveLength(1));
    await waitFor(async () => expect(await rowOf('VAT16')).toHaveFocus());
  });

  it('a used tax has no delete', async () => {
    api([VAT16, { ...VAT0, in_use: true }]);
    open();
    const menu = await openMenu(await rowOf('VAT0'));
    for (const item of ['تعديل', 'تعطيل']) expect(within(menu).getByRole('menuitem', { name: item })).toBeInTheDocument();
    expect(within(menu).queryByRole('menuitem', { name: 'حذف' })).toBeNull();
  });

  it('a default tax has no switch-off and no delete', async () => {
    api([VAT16, { ...VAT0, is_default_purchase: true }, { ...VAT0, id: 3, code: 'VAT5', rate: '5.0000' }]);
    open();
    for (const code of ['VAT16', 'VAT0']) {
      const menu = await openMenu(await rowOf(code));
      expect(within(menu).getByRole('menuitem', { name: 'تعديل' })).toBeInTheDocument();
      expect(within(menu).queryByRole('menuitem', { name: 'تعطيل' })).toBeNull();
      expect(within(menu).queryByRole('menuitem', { name: 'حذف' })).toBeNull();
      fireEvent.keyDown(menu, { key: 'Escape' });
      await waitFor(() => expect(screen.queryByRole('menu')).toBeNull());
    }
    expect(within(await rowOf('VAT0')).getByText('افتراضية للمشتريات')).toBeInTheDocument();
    expect(within(await rowOf('VAT0')).queryByText('افتراضية للمبيعات')).toBeNull();
    const other = await openMenu(await rowOf('VAT5'));
    for (const item of ['تعديل', 'تعطيل', 'حذف']) expect(within(other).getByRole('menuitem', { name: item })).toBeInTheDocument();
  });

  it('adds a tax on the two system accounts, the row shows the rate the API gives', async () => {
    const { sent, bodies } = api([VAT16]);
    open();
    fireEvent.click(await screen.findByRole('button', { name: 'ضريبة جديدة' }));
    const dialog = await screen.findByRole('dialog', { name: 'ضريبة جديدة' });
    fireEvent.change(within(dialog).getByLabelText(/الرمز/), { target: { value: 'VAT10' } });
    fireEvent.change(within(dialog).getByLabelText(/الاسم/), { target: { value: 'ضريبة مخفضة' } });
    // Arabic-Indic digits are read as Western ones.
    fireEvent.change(within(dialog).getByLabelText(/النسبة/), { target: { value: '١٠٫٥' } });
    await waitFor(() => expect(within(dialog).getByDisplayValue(/ضريبة المخرجات/)).toBeInTheDocument());
    fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));
    expect(await screen.findByText('تمت إضافة الضريبة')).toBeInTheDocument();
    expect(within(await rowOf('VAT10')).getByText('10.5000%')).toBeInTheDocument();
    expect(sent).toEqual(['create VAT10']);
    expect(bodies[0]).toEqual({ code: 'VAT10', name: 'ضريبة مخفضة', rate: '10.5', sales_account_id: 21, purchase_account_id: 11 });
  });

  it('an accountant sees the default badges without the link to S1-12', async () => {
    api([VAT16], { me: 'accountant' });
    open();
    const row = await rowOf('VAT16');
    expect(within(row).getByText('افتراضية للمبيعات').closest('a')).toBeNull();
    expect(within(row).getByText('افتراضية للمشتريات').closest('a')).toBeNull();
  });

  it('switches a tax off, and on again, from the row menu', async () => {
    const { sent } = api([VAT16, VAT0]);
    open('/taxes?filter%5Bis_active%5D=');
    await choose('VAT0', 'تعطيل');
    await waitFor(async () => expect(within(await rowOf('VAT0')).getByText('معطَّل')).toBeInTheDocument());
    await choose('VAT0', 'تفعيل');
    await waitFor(async () => expect(within(await rowOf('VAT0')).getByText('نشط')).toBeInTheDocument());
    expect(sent).toEqual(['deactivate 2', 'activate 2']);
  });

  it('a tax the settings made the default since the list was read: its switch-off refusal shows in a toast', async () => {
    const { state } = api([VAT16, VAT0]);
    open();
    await rowOf('VAT0');
    state.taxes[1]!.is_default_sales = true;
    await choose('VAT0', 'تعطيل');
    expect(await screen.findByText('غيّر الضريبة الافتراضية في الإعدادات أولاً')).toBeInTheDocument();
  });

  it('with no tax, the empty state offers "ضريبة جديدة"; with a search, "مسح التصفية"', async () => {
    api([]);
    open();
    expect(await screen.findByText('لا ضرائب بعد. أضف ضريبة لتختارها في سطور الفواتير')).toBeInTheDocument();
    expect(screen.getAllByRole('button', { name: 'ضريبة جديدة' }).length).toBeGreaterThan(0);
    fireEvent.change(screen.getByRole('searchbox'), { target: { value: 'XYZ' } });
    expect(await screen.findByText('لا ضرائب بهذا البحث')).toBeInTheDocument();
    // The empty state's, beside the filter bar's own.
    expect(screen.getAllByRole('button', { name: 'مسح التصفية' })).toHaveLength(2);
  });

  it('a switch-off that fails offline says so in a toast', async () => {
    api([VAT16, VAT0]);
    open();
    await rowOf('VAT0');
    server.use(http.post('*/api/v1/taxes/:id/deactivate', () => HttpResponse.error()));
    await choose('VAT0', 'تعطيل');
    expect(await screen.findByText('لم يتم، حاول مرة أخرى')).toBeInTheDocument();
  });

  it('Enter on a focused row opens its edit', async () => {
    api([VAT16]);
    open();
    const row = await rowOf('VAT16');
    row.focus();
    fireEvent.keyDown(row, { key: 'Enter' });
    expect(await screen.findByRole('dialog', { name: 'تعديل ضريبة' })).toBeInTheDocument();
  });

  it('a read-only company sees the list without "ضريبة جديدة" or row menus', async () => {
    api([VAT16], { me: 'read_only' });
    open();
    const row = await rowOf('VAT16');
    expect(within(row).queryByRole('button', { name: /^إجراءات/ })).toBeNull();
    expect(screen.queryByRole('button', { name: 'ضريبة جديدة' })).toBeNull();
  });
});

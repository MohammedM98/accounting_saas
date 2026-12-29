import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeAll, describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { recordHref } from '@/features/audit-log/columns';
import type { AuditRow } from '@/features/audit-log/api';
import { holds } from '@/lib/permissions';
import { slowQuestion } from '@/test/closing';
import { meAnswers, type MeAnswer } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S2-08 Cost centers (docs/screens/S2.md, PK-05-P4-05) on the API of PK-05-P3-08 mocked as it answers:
// `GET /api/v1/cost-centers` one level per call with `filter[parent_id]`, `filter[postable]=1` for the
// pickers (final and active only); `POST` and `PUT` answer the center or 422 `validation_failed` on
// `parent_id`; `DELETE` answers 409 `has_history` when a line names the center (R-12). S2-06's draft
// with a switched-off center answers 422 `cost_center_not_postable` on its line (LineRules, V-13). The
// server half of each example is backend/tests/Feature/Accounting/CostCentersTest.php.

beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});

type Center = { id: number; parent_id: number | null; code: string; name: string; is_group: boolean; is_active: boolean };

const CENTERS: Center[] = [
  { id: 1, parent_id: null, code: 'BR', name: 'الفروع', is_group: true, is_active: true },
  { id: 2, parent_id: 1, code: 'BR-01', name: 'المعرض', is_group: false, is_active: true },
  { id: 3, parent_id: 1, code: 'BR-02', name: 'المستودع', is_group: false, is_active: true },
  { id: 4, parent_id: null, code: 'PR', name: 'المشاريع', is_group: false, is_active: true },
];

const NOT_POSTABLE = 'مركز التكلفة يجب أن يكون فرعياً ونشطاً';

function api({ me = 'owner' as MeAnswer, centers = CENTERS, history = [] as number[] } = {}) {
  const state = { centers: centers.map((c) => ({ ...c })) };
  const reads: string[] = [];
  const sent: string[] = [];
  const bodies: unknown[] = [];
  const find = (id: unknown) => state.centers.find((c) => String(c.id) === id)!;
  const withCount = (c: Center) => ({ ...c, children_count: state.centers.filter((x) => x.parent_id === c.id).length, path: null });
  const refuse = (field: string, message: string) => HttpResponse.json({ message: 'البيانات المدخلة غير صحيحة', code: 'validation_failed', errors: { [field]: [message] } }, { status: 422 });
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json(meAnswers[me])),
    http.get('*/api/v1/cost-centers', ({ request }) => {
      const q = new URL(request.url).searchParams;
      reads.push(decodeURIComponent(q.toString()));
      const search = q.get('search');
      const parent = q.get('filter[parent_id]');
      let rows = state.centers.filter((c) => (search ? c.name.includes(search) || c.code.startsWith(search) : parent === null || String(c.parent_id) === parent));
      if (q.get('filter[is_active]')) rows = rows.filter((c) => c.is_active === (q.get('filter[is_active]') === '1'));
      if (q.get('filter[is_group]')) rows = rows.filter((c) => c.is_group === (q.get('filter[is_group]') === '1'));
      if (q.get('filter[postable]') === '1') rows = rows.filter((c) => !c.is_group && c.is_active);
      return HttpResponse.json({ data: rows.map(withCount), meta: { page: 1, per_page: Number(q.get('per_page')), total: rows.length } });
    }),
    http.get('*/api/v1/cost-centers/:id', ({ params }) => HttpResponse.json({ data: { ...withCount(find(params.id)), parent: null } })),
    http.post('*/api/v1/cost-centers', async ({ request }) => {
      const body = (await request.json()) as Omit<Center, 'id' | 'is_active'>;
      sent.push('create');
      bodies.push(body);
      const parent = state.centers.find((c) => c.id === body.parent_id);
      if (parent && !parent.is_group) return refuse('parent_id', 'المركز الأب يجب أن يكون مركزاً رئيسياً، وليس المركز نفسه أو أحد فروعه');
      const saved = { ...body, id: 10 + state.centers.length, is_active: true };
      state.centers.push(saved);
      return HttpResponse.json({ data: { ...withCount(saved), parent: null } }, { status: 201 });
    }),
    http.put('*/api/v1/cost-centers/:id', async ({ params, request }) => {
      const body = (await request.json()) as Omit<Center, 'id' | 'is_active'>;
      sent.push(`update ${String(params.id)}`);
      bodies.push(body);
      const row = Object.assign(find(params.id), body);
      return HttpResponse.json({ data: { ...withCount(row), parent: null } });
    }),
    http.post('*/api/v1/cost-centers/:id/:action', ({ params }) => {
      const row = find(params.id);
      sent.push(`${String(params.action)} ${row.code}`);
      row.is_active = params.action === 'activate';
      return HttpResponse.json({ data: { ...withCount(row), parent: null } });
    }),
    http.delete('*/api/v1/cost-centers/:id', ({ params }) => {
      const row = find(params.id);
      sent.push(`delete ${row.code}`);
      if (history.includes(row.id)) return HttpResponse.json({ message: 'لا يمكن حذف هذا السجل لأن له حركات', code: 'has_history' }, { status: 409 });
      state.centers = state.centers.filter((c) => c !== row);
      return HttpResponse.json({ data: { deleted: true } });
    }),
  );
  return { state, reads, sent, bodies };
}

function open(path = '/cost-centers') {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

// The first wait covers the app's cold start (lazy route, /me, the shell's lists).
const table = () => screen.findByRole('table', { name: 'مراكز التكلفة' }, { timeout: 5000 });
const bodyRows = (t: HTMLElement) => within(t).getAllByRole('row').filter((row) => row.closest('tbody'));
const rowOf = async (name: string) => {
  const t = await table();
  await within(t).findByText(name);
  return bodyRows(t).find((row) => within(row).queryByText(name))!;
};
const expand = async (name: string) => fireEvent.click(within(await rowOf(name)).getByRole('button', { name: `فتح ${name}` }));
const openMenu = async (name: string) => {
  fireEvent.pointerDown(within(await rowOf(name)).getByRole('button', { name: /^إجراءات/ }), { button: 0, ctrlKey: false });
  return screen.findByRole('menu');
};
const items = (menu: HTMLElement) => within(menu).getAllByRole('menuitem').map((item) => item.textContent);

describe('S2-08 Cost centers', () => {
  it('Given a center named on a posted line, when it is deleted, then it is refused with has_history', async () => {
    const { sent } = api({ history: [2] });
    open();
    await expand('الفروع');
    fireEvent.click(within(await openMenu('المعرض')).getByRole('menuitem', { name: 'حذف' }));
    const dialog = await screen.findByRole('alertdialog');
    fireEvent.click(within(dialog).getByRole('button', { name: 'حذف' }));
    expect(await within(dialog).findByText('لا يمكن حذف هذا السجل لأن له حركات')).toBeInTheDocument();
    expect(sent).toEqual(['delete BR-01']);
    fireEvent.click(within(dialog).getByRole('button', { name: 'إلغاء' }));
    expect(await rowOf('المعرض')).toBeDefined();
  });

  it('a cancelled question keeps its words while it closes and gives the focus back to its own row', async () => {
    api();
    open();
    const cancel = slowQuestion();
    for (const item of ['تعطيل', 'حذف']) {
      fireEvent.click(within(await openMenu('المشاريع')).getByRole('menuitem', { name: item }));
      await cancel('المشاريع');
      await waitFor(async () => expect(await rowOf('المشاريع')).toHaveFocus());
    }
  });

  it('after a delete the row leaves and the focus goes to the first row left', async () => {
    api();
    open();
    fireEvent.click(within(await openMenu('المشاريع')).getByRole('menuitem', { name: 'حذف' }));
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'حذف' }));
    await waitFor(async () => expect(bodyRows(await table())).toHaveLength(1));
    await waitFor(async () => expect(await rowOf('الفروع')).toHaveFocus());
  });

  it('Given a final center chosen as parent, when a new center is saved, then it is refused with validation_failed beside the parent', async () => {
    // The picker offers groups only (`filter[is_group]=1`); a final center can still reach the server
    // (a center made final after the dialog read it), so the refusal is the server's.
    const { state, sent, bodies, reads } = api();
    open();
    await rowOf('المشاريع');
    fireEvent.click(screen.getByRole('button', { name: 'مركز تكلفة جديد' }));
    const dialog = await screen.findByRole('dialog', { name: 'مركز تكلفة جديد' });
    const parent = within(dialog).getByRole('combobox', { name: /^المركز الأب/ });
    fireEvent.change(parent, { target: { value: 'الفروع' } });
    fireEvent.click(await screen.findByRole('option', { name: /الفروع/ }, { timeout: 3000 }));
    expect(reads.some((read) => read.includes('filter[is_group]=1') && !read.includes('filter[is_active]') && read.includes('search=الفروع'))).toBe(true);
    fireEvent.change(within(dialog).getByRole('textbox', { name: /^الرمز/ }), { target: { value: 'BR-03' } });
    fireEvent.change(within(dialog).getByRole('textbox', { name: /^الاسم/ }), { target: { value: 'نقطة البيع' } });
    // Made final on the server meanwhile.
    state.centers[0]!.is_group = false;
    fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));
    // The refusal follows the field's hint.
    await waitFor(() => expect(within(dialog).getByRole('combobox', { name: /^المركز الأب/ })).toHaveAccessibleDescription(/المركز الأب يجب أن يكون مركزاً رئيسياً، وليس المركز نفسه أو أحد فروعه$/));
    expect(sent).toEqual(['create']);
    expect(bodies).toEqual([{ parent_id: 1, code: 'BR-03', name: 'نقطة البيع', is_group: false }]);
    // The dialog stays open with what was typed.
    expect(within(dialog).getByRole('textbox', { name: /^الاسم/ })).toHaveValue('نقطة البيع');
    expect(screen.getByRole('dialog', { name: 'مركز تكلفة جديد' })).toBeInTheDocument();
  });

  it('Given a center switched off, when S2-06 opens its cost-center picker, then the center is not offered, and a draft sent with its id is refused with cost_center_not_postable', async () => {
    const { sent, reads } = api({ me: 'accountant' });
    journalApi();
    const router = open();
    await expand('الفروع');
    fireEvent.click(within(await openMenu('المعرض')).getByRole('menuitem', { name: 'تعطيل' }));
    const dialog = await screen.findByRole('alertdialog');
    fireEvent.click(within(dialog).getByRole('button', { name: 'تعطيل' }));
    expect(await screen.findByText('عُطِّل ⁨المعرض⁩')).toBeInTheDocument();
    expect(sent).toEqual(['deactivate BR-01']);

    // S2-06's picker asks for final and active centers only.
    await router.navigate('/journal-entries/new');
    const picker = await screen.findByRole('combobox', { name: 'مركز التكلفة، السطر 1' }, { timeout: 5000 });
    fireEvent.change(picker, { target: { value: 'BR' } });
    expect(await screen.findByRole('option', { name: /المستودع/ }, { timeout: 3000 })).toBeInTheDocument();
    expect(screen.queryByRole('option', { name: /المعرض/ })).toBeNull();
    expect(reads.at(-1)).toContain('filter[postable]=1');

    // A draft saved before the switch-off still names it: the server refuses it beside the line.
    await router.navigate('/journal-entries/5/edit');
    expect(await screen.findByRole('heading', { level: 1, name: 'قيد يومية' })).toBeInTheDocument();
    fireEvent.change(await screen.findByLabelText(/^المرجع/, { selector: 'input' }), { target: { value: 'INV-77' } });
    fireEvent.click((await screen.findAllByRole('button', { name: 'حفظ كمسودة' }))[0]!);
    await waitFor(() => expect(journalSent).toEqual([{ cost_center_id: 2 }]));
    expect(await screen.findByRole('combobox', { name: 'مركز التكلفة، السطر 1' })).toHaveAccessibleDescription(NOT_POSTABLE);
  });

  it('a failed "تفعيل" with no API message says the screen\'s own words', async () => {
    api({ centers: CENTERS.map((c) => (c.id === 4 ? { ...c, is_active: false } : c)) });
    server.use(http.post('*/api/v1/cost-centers/:id/activate', () => new HttpResponse('<html>Bad Gateway</html>', { status: 502, headers: { 'Content-Type': 'text/html' } })));
    open('/cost-centers?filter[is_active]=');
    fireEvent.click(within(await openMenu('المشاريع')).getByRole('menuitem', { name: 'تفعيل' }));
    expect(await screen.findByText('تعذّر تنفيذ الإجراء. أعد المحاولة')).toBeInTheDocument();
  });

  it('Enter on "مركز رئيسي", the last field, saves the form and leaves the switch as it was', async () => {
    const { sent, bodies } = api();
    open();
    fireEvent.keyDown(await rowOf('المشاريع'), { key: 'Enter' });
    const dialog = await screen.findByRole('dialog', { name: 'تعديل مركز تكلفة' });
    fireEvent.keyDown(within(dialog).getByRole('switch', { name: /^مركز رئيسي/ }), { key: 'Enter' });
    await waitFor(() => expect(sent).toEqual(['update 4']));
    expect(bodies).toEqual([{ parent_id: null, code: 'PR', name: 'المشاريع', is_group: false }]);
  });

  it('Given a data-entry user, when they open /cost-centers, then the 403 page shows (refused)', async () => {
    const { reads } = api({ me: 'data_entry' });
    open();
    expect(await screen.findByRole('heading', { name: /لا تملك صلاحية/ }, { timeout: 5000 })).toBeInTheDocument();
    expect(reads).toEqual([]);
  });

  it('opens on the top level of active centers, and a group loads its children when it opens', async () => {
    const { reads } = api();
    open();
    const t = await table();
    await within(t).findByText('الفروع');
    expect(reads).toEqual(['page=1&per_page=100&sort=code&filter[is_active]=1&filter[parent_id]=null']);
    const top = await rowOf('الفروع');
    // The kind badge and the count of sub-centers.
    expect(within(top).getByText('مركز رئيسي')).toBeInTheDocument();
    expect(within(await rowOf('المشاريع')).getByText('مركز فرعي')).toBeInTheDocument();
    expect(screen.getByText('مركزان في المستوى الأعلى')).toBeInTheDocument();
    await expand('الفروع');
    expect(await within(t).findByText('المستودع')).toBeInTheDocument();
    expect(reads.at(-1)).toBe('page=1&per_page=100&sort=code&filter[is_active]=1&filter[parent_id]=1');
  });

  it('a group offers "إضافة مركز فرعي", which opens the dialog under it and saves the new center there', async () => {
    const { sent, bodies } = api();
    open();
    expect(items(await openMenu('الفروع'))).toEqual(['إضافة مركز فرعي', 'تعديل', 'تعطيل', 'حذف']);
    fireEvent.keyDown(screen.getByRole('menu'), { key: 'Escape' });
    expect(items(await openMenu('المشاريع'))).toEqual(['تعديل', 'تعطيل', 'حذف']);
    fireEvent.keyDown(screen.getByRole('menu'), { key: 'Escape' });
    fireEvent.click(within(await openMenu('الفروع')).getByRole('menuitem', { name: 'إضافة مركز فرعي' }));
    const dialog = await screen.findByRole('dialog', { name: 'مركز تكلفة جديد' });
    expect(within(dialog).getByRole('combobox', { name: /^المركز الأب/ })).toHaveValue('الفروع');
    fireEvent.change(within(dialog).getByRole('textbox', { name: /^الرمز/ }), { target: { value: 'BR-03' } });
    fireEvent.change(within(dialog).getByRole('textbox', { name: /^الاسم/ }), { target: { value: 'نقطة البيع' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));
    expect(await screen.findByText('تمت إضافة مركز التكلفة')).toBeInTheDocument();
    expect(sent).toEqual(['create']);
    expect(bodies).toEqual([{ parent_id: 1, code: 'BR-03', name: 'نقطة البيع', is_group: false }]);
  });

  it('"تعديل" opens the dialog with the center, and saves the whole form with PUT', async () => {
    const { sent, bodies } = api();
    open();
    fireEvent.keyDown(await rowOf('المشاريع'), { key: 'Enter' });
    const dialog = await screen.findByRole('dialog', { name: 'تعديل مركز تكلفة' });
    expect(within(dialog).getByRole('textbox', { name: /^الرمز/ })).toHaveValue('PR');
    expect(within(dialog).getByRole('switch', { name: /^مركز رئيسي/ })).not.toBeChecked();
    fireEvent.change(within(dialog).getByRole('textbox', { name: /^الاسم/ }), { target: { value: 'مشاريع البناء' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));
    await waitFor(() => expect(sent).toEqual(['update 4']));
    expect(bodies).toEqual([{ parent_id: null, code: 'PR', name: 'مشاريع البناء', is_group: false }]);
    expect(await rowOf('مشاريع البناء')).toBeDefined();
  });

  it('with no center yet, the empty state says what centers are for and offers "مركز تكلفة جديد"', async () => {
    api({ centers: [] });
    open();
    expect(await screen.findByText('مراكز التكلفة اختيارية، وتفيد في التقارير حسب القسم أو المشروع', undefined, { timeout: 5000 })).toBeInTheDocument();
    expect(screen.queryByText(/المستوى الأعلى/)).toBeNull();
    fireEvent.click(screen.getAllByRole('button', { name: 'مركز تكلفة جديد' }).at(-1)!);
    expect(await screen.findByRole('dialog', { name: 'مركز تكلفة جديد' })).toBeInTheDocument();
  });

  it('a read-only company sees the tree without "مركز تكلفة جديد" or row menus', async () => {
    api({ me: 'read_only' });
    open();
    const row = await rowOf('الفروع');
    expect(screen.queryByRole('button', { name: 'مركز تكلفة جديد' })).toBeNull();
    expect(within(row).queryByRole('button', { name: /^إجراءات/ })).toBeNull();
  });

  it("S1-13's rows of a cost center link to S2-08 for cost-centers.manage", () => {
    const row = { auditable_type: 'cost_centers', auditable_id: 2, label: 'BR-01 المعرض', event: 'updated' } as AuditRow;
    expect(recordHref(row, (ability) => holds(meAnswers.accountant.data, ability))).toBe('/cost-centers');
    expect(recordHref(row, (ability) => holds(meAnswers.viewer.data, ability))).toBeUndefined();
  });
});

// S2-06's calls for the third example: a draft (id 5) whose first line names the center "المعرض" (id 2).
let journalSent: { cost_center_id: number | null }[] = [];
function journalApi() {
  journalSent = [];
  const line = (no: number, account: { id: number; code: string; name_ar: string }, debit: string | null, credit: string | null, center: { id: number; code: string; name: string } | null) => ({
    line_no: no,
    account: { ...account, is_control: false },
    cost_center: center,
    description: null,
    currency: { id: 1, code: 'ILS', decimal_places: 2 },
    exchange_rate: '1.00000000',
    debit,
    credit,
    base_debit: '0.0000',
    base_credit: '0.0000',
  });
  const draft = {
    id: 5,
    number: null,
    entry_date: '2026-03-15',
    type: 'manual',
    status: 'draft',
    description: 'مصاريف المعرض',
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
    lines: [line(1, { id: 51, code: '5101', name_ar: 'الرواتب' }, '300.0000', null, { id: 2, code: 'BR-01', name: 'المعرض' }), line(2, { id: 11, code: '1101', name_ar: 'الصندوق الرئيسي' }, null, '300.0000', null)],
  };
  server.use(
    http.get('*/api/v1/fiscal-years', () => HttpResponse.json({ data: [{ id: 7, name: '2026', start_date: '2026-01-01', end_date: '2026-12-31', status: 'open', closed_at: null, closed_by: null, closing_entry: null }], meta: { page: 1, per_page: 100, total: 1, next_year: { name: '', start_date: '', end_date: '' } } })),
    http.get('*/api/v1/branches', () => HttpResponse.json({ data: [{ id: 1, code: '01', name: 'الفرع الرئيسي', address: null, phone: null, is_default: true, is_active: true }], meta: { page: 1, per_page: 100, total: 1 } })),
    http.get('*/api/v1/currencies', () => HttpResponse.json({ data: [{ id: 1, code: 'ILS', name_ar: 'شيكل', decimal_places: 2, is_base: true }], meta: { page: 1, per_page: 100, total: 1 } })),
    http.get('*/api/v1/accounts', () => HttpResponse.json({ data: [], meta: { page: 1, per_page: 25, total: 0 } })),
    http.get('*/api/v1/journal-entries', () => HttpResponse.json({ data: [], meta: { page: 1, per_page: 25, total: 0, currency_code: 'ILS' } })),
    http.get('*/api/v1/journal-entries/:id', () => HttpResponse.json({ data: draft })),
    http.put('*/api/v1/journal-entries/:id', async ({ request }) => {
      const body = (await request.json()) as { lines: { cost_center_id: number | null }[] };
      journalSent.push({ cost_center_id: body.lines[0]!.cost_center_id });
      return HttpResponse.json({ message: 'البيانات المدخلة غير صحيحة', code: 'validation_failed', errors: { 'lines.0.cost_center_id': [NOT_POSTABLE] } }, { status: 422 });
    }),
  );
}

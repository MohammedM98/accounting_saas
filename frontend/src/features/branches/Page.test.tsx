import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeAll, describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { slowQuestion } from '@/test/closing';
import { meAnswers, type MeAnswer } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S1-11 Branches (docs/screens/S1.md, PK-03-P4-01), on the API of PK-03-P3-06 mocked as it answers:
// `GET /api/v1/branches` pages, sorts, filters and searches; the writes answer the branch, or 409
// `has_history` and `plan_limit_reached`, or 422 `validation_failed` on `is_default`. The server half
// of each example is backend/tests/Feature/Core/BranchesTest.php.

beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});

type Branch = { id: number; code: string; name: string; address: string | null; phone: string | null; is_default: boolean; is_active: boolean };

const MAIN: Branch = { id: 1, code: 'MAIN', name: 'الفرع الرئيسي', address: null, phone: null, is_default: true, is_active: true };
const RAMALLAH: Branch = { id: 2, code: 'RAM', name: 'رام الله', address: 'شارع الإرسال', phone: '022951234', is_default: false, is_active: true };
const NABLUS: Branch = { id: 3, code: 'NAB', name: 'نابلس', address: null, phone: null, is_default: false, is_active: true };

function api(branches: Branch[], { me = 'owner' as MeAnswer, maxBranches = Infinity, history = [] as number[] } = {}) {
  const state = { branches: branches.map((b) => ({ ...b })), defaultBranchId: branches.find((b) => b.is_default)?.id ?? null };
  const sent: string[] = [];
  const reads: string[] = [];
  const refuse = (field: string, message: string) => HttpResponse.json({ message: 'البيانات المدخلة غير صحيحة', code: 'validation_failed', errors: { [field]: [message] } }, { status: 422 });
  const find = (id: unknown) => state.branches.find((b) => String(b.id) === id)!;
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json(meAnswers[me])),
    http.get('*/api/v1/branches', ({ request }) => {
      const q = new URL(request.url).searchParams;
      reads.push(q.toString());
      let rows = state.branches;
      const search = q.get('search');
      if (search) rows = rows.filter((b) => b.name.includes(search) || b.code.includes(search));
      if (q.get('filter[is_active]')) rows = rows.filter((b) => b.is_active === (q.get('filter[is_active]') === '1'));
      return HttpResponse.json({ data: rows, meta: { page: 1, per_page: 25, total: rows.length } });
    }),
    http.post('*/api/v1/branches', async ({ request }) => {
      const body = (await request.json()) as Branch;
      sent.push(`create ${body.code}`);
      if (state.branches.filter((b) => b.is_active).length >= maxBranches) {
        return HttpResponse.json({ message: 'بلغت حدّ الفروع في خطتك', code: 'plan_limit_reached' }, { status: 409 });
      }
      const row = { ...body, id: state.branches.length + 1, is_default: false, is_active: true };
      state.branches.push(row);
      return HttpResponse.json({ data: row }, { status: 201 });
    }),
    http.put('*/api/v1/branches/:id', async ({ params, request }) => {
      const row = find(params.id);
      sent.push(`update ${row.id}`);
      Object.assign(row, await request.json());
      return HttpResponse.json({ data: row });
    }),
    http.post('*/api/v1/branches/:id/make-default', ({ params }) => {
      const row = find(params.id);
      sent.push(`make-default ${row.id}`);
      for (const b of state.branches) b.is_default = b.id === row.id;
      state.defaultBranchId = row.id;
      return HttpResponse.json({ data: row });
    }),
    http.post('*/api/v1/branches/:id/deactivate', ({ params }) => {
      const row = find(params.id);
      sent.push(`deactivate ${row.id}`);
      if (row.is_default) return refuse('is_default', 'لا يُعطَّل الفرع الافتراضي');
      row.is_active = false;
      return HttpResponse.json({ data: row });
    }),
    http.post('*/api/v1/branches/:id/activate', ({ params }) => {
      const row = find(params.id);
      sent.push(`activate ${row.id}`);
      row.is_active = true;
      return HttpResponse.json({ data: row });
    }),
    http.delete('*/api/v1/branches/:id', ({ params }) => {
      const row = find(params.id);
      sent.push(`delete ${row.id}`);
      if (history.includes(row.id)) return HttpResponse.json({ message: 'لا يمكن حذف هذا السجل لأن له حركات', code: 'has_history' }, { status: 409 });
      state.branches = state.branches.filter((b) => b !== row);
      return HttpResponse.json({ data: { deleted: true } });
    }),
  );
  return { state, sent, reads };
}

function open(path = '/branches') {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

const table = () => screen.findByRole('table', { name: 'الفروع' });
const bodyRows = (t: HTMLElement) => within(t).getAllByRole('row').filter((row) => row.closest('tbody'));
const rowOf = async (name: string) => bodyRows(await table()).find((row) => row.textContent?.includes(name));
const openMenu = (row: HTMLElement) => {
  fireEvent.pointerDown(within(row).getByRole('button', { name: /^إجراءات/ }), { button: 0, ctrlKey: false });
  return screen.findByRole('menu');
};
const choose = async (name: string, item: string) => fireEvent.click(within(await openMenu((await rowOf(name))!)).getByRole('menuitem', { name: item }));

describe('S1-11 Branches', () => {
  it('Given a branch named on a posted invoice, when the owner deletes it, then it is refused with has_history and the row stays', async () => {
    const { sent } = api([MAIN, RAMALLAH], { history: [2] });
    open();
    await choose('رام الله', 'حذف');
    const dialog = await screen.findByRole('alertdialog');
    fireEvent.click(within(dialog).getByRole('button', { name: 'حذف' }));
    expect(await within(dialog).findByText('لا يمكن حذف هذا السجل لأن له حركات')).toBeInTheDocument();
    expect(sent).toEqual(['delete 2']);
    fireEvent.click(within(dialog).getByRole('button', { name: 'إلغاء' }));
    expect(await rowOf('رام الله')).toBeDefined();
  });

  it('a cancelled question keeps its words while it closes and gives the focus back to its own row', async () => {
    api([MAIN, RAMALLAH]);
    open();
    const cancel = slowQuestion();
    await choose('رام الله', 'حذف');
    await cancel('رام الله');
    await waitFor(async () => expect(await rowOf('رام الله')).toHaveFocus());
  });

  it('after a delete the row leaves and the focus goes to the first row left', async () => {
    api([MAIN, RAMALLAH]);
    open();
    await choose('رام الله', 'حذف');
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'حذف' }));
    await waitFor(async () => expect(bodyRows(await table())).toHaveLength(1));
    await waitFor(async () => expect(await rowOf('الفرع الرئيسي')).toHaveFocus());
  });

  it('Given a plan with max_branches = 1, when the owner adds a second branch, then it is refused with plan_limit_reached', async () => {
    const { sent, state } = api([MAIN], { maxBranches: 1 });
    open();
    fireEvent.click(await screen.findByRole('button', { name: 'فرع جديد' }));
    const dialog = await screen.findByRole('dialog', { name: 'فرع جديد' });
    fireEvent.change(within(dialog).getByLabelText(/الرمز/), { target: { value: 'RAM' } });
    fireEvent.change(within(dialog).getByLabelText(/الاسم/), { target: { value: 'رام الله' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));
    // The refusal shows inside the dialog, which stays open with what was typed (ui-prompts 1.3).
    expect(await within(dialog).findByText('بلغت حدّ الفروع في خطتك')).toBeInTheDocument();
    expect(within(dialog).getByLabelText(/الرمز/)).toHaveValue('RAM');
    expect(sent).toEqual(['create RAM']);
    expect(state.branches).toHaveLength(1);
  });

  it('Given the default branch, when its row menu opens, then it has no "تعطيل"', async () => {
    api([MAIN, RAMALLAH]);
    open();
    const main = (await rowOf('الفرع الرئيسي'))!;
    expect(within(main).getByText('الافتراضي')).toBeInTheDocument();
    const menu = await openMenu(main);
    expect(within(menu).getByRole('menuitem', { name: 'تعديل' })).toBeInTheDocument();
    // Nor "حذف", nor "جعله الافتراضي" (decision 64).
    expect(within(menu).queryByRole('menuitem', { name: 'تعطيل' })).toBeNull();
    expect(within(menu).queryByRole('menuitem', { name: 'حذف' })).toBeNull();
    expect(within(menu).queryByRole('menuitem', { name: 'جعله الافتراضي' })).toBeNull();
    fireEvent.keyDown(menu, { key: 'Escape' });
    const other = await openMenu((await rowOf('رام الله'))!);
    for (const item of ['تعديل', 'جعله الافتراضي', 'تعطيل', 'حذف']) expect(within(other).getByRole('menuitem', { name: item })).toBeInTheDocument();
  });

  it('Given branch B is made the default, when the list reloads, then only B has the badge "الافتراضي" and the setting default_branch_id is B', async () => {
    const { sent, state } = api([MAIN, RAMALLAH, NABLUS]);
    open();
    await choose('نابلس', 'جعله الافتراضي');
    expect(await screen.findByText('أصبح ⁨نابلس⁩ الفرع الافتراضي')).toBeInTheDocument();
    await waitFor(async () => expect(within((await rowOf('نابلس'))!).queryByText('الافتراضي')).not.toBeNull());
    expect(within((await rowOf('الفرع الرئيسي'))!).queryByText('الافتراضي')).toBeNull();
    expect(within((await rowOf('رام الله'))!).queryByText('الافتراضي')).toBeNull();
    expect(sent).toEqual(['make-default 3']);
    expect(state.defaultBranchId).toBe(3);
  });

  it('opens on every branch, a switched-off one with its badge and "تفعيل" (decision 74)', async () => {
    const { reads, sent } = api([MAIN, { ...RAMALLAH, is_active: false }]);
    open();
    const ramallah = (await rowOf('رام الله'))!;
    expect(within(ramallah).getByText('معطَّل')).toBeInTheDocument();
    // The list's own read, whichever comes first with the shell's switch (filter[is_active]=1).
    expect(reads.filter((query) => !query.includes('filter%5Bis_active%5D'))).toEqual(['page=1&per_page=25&sort=code']);
    await choose('رام الله', 'تفعيل');
    await waitFor(async () => expect(within((await rowOf('رام الله'))!).getByText('نشط')).toBeInTheDocument());
    expect(sent).toEqual(['activate 2']);
  });

  it("a row action's validation_failed shows its message in a toast", async () => {
    // The default branch has no "تعطيل"; a list read before another owner moved the default still offers it.
    const { state } = api([MAIN, RAMALLAH]);
    open();
    await rowOf('رام الله');
    state.branches[1]!.is_default = true;
    await choose('رام الله', 'تعطيل');
    expect(await screen.findByText('لا يُعطَّل الفرع الافتراضي')).toBeInTheDocument();
  });

  it('adds a branch from the dialog, and edits a row opened by Enter', async () => {
    const { sent } = api([MAIN]);
    open();
    fireEvent.click(await screen.findByRole('button', { name: 'فرع جديد' }));
    let dialog = await screen.findByRole('dialog', { name: 'فرع جديد' });
    fireEvent.change(within(dialog).getByLabelText(/الرمز/), { target: { value: 'NAB' } });
    fireEvent.change(within(dialog).getByLabelText(/الاسم/), { target: { value: 'نابلس' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));
    expect(await screen.findByText('تمت إضافة الفرع')).toBeInTheDocument();
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    const row = (await waitFor(async () => (await rowOf('نابلس'))!))!;

    row.focus();
    fireEvent.keyDown(row, { key: 'Enter' });
    dialog = await screen.findByRole('dialog', { name: 'تعديل فرع' });
    expect(within(dialog).getByLabelText(/الرمز/)).toHaveValue('NAB');
    fireEvent.change(within(dialog).getByLabelText(/الاسم/), { target: { value: 'نابلس الجديدة' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));
    expect(await screen.findByText('تم الحفظ')).toBeInTheDocument();
    expect(await waitFor(async () => (await rowOf('نابلس الجديدة'))!)).toBeDefined();
    expect(sent).toEqual(['create NAB', 'update 2']);
  });

  it('edit from the row menu, closed by Escape, gives the focus back to the row', async () => {
    api([MAIN]);
    open();
    await choose('الفرع الرئيسي', 'تعديل');
    const dialog = await screen.findByRole('dialog', { name: 'تعديل فرع' });
    fireEvent.keyDown(dialog, { key: 'Escape' });
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    await waitFor(async () => expect(await rowOf('الفرع الرئيسي')).toHaveFocus());
  });

  it('Escape after typing asks before closing the dialog, and "إلغاء" keeps what was typed (decision 93)', async () => {
    api([MAIN]);
    open();
    await choose('الفرع الرئيسي', 'تعديل');
    let dialog = await screen.findByRole('dialog', { name: 'تعديل فرع' });
    const name = within(dialog).getByLabelText(/الاسم/);
    fireEvent.change(name, { target: { value: 'الفرع الرئيسي الجديد' } });
    fireEvent.keyDown(name, { key: 'Escape' });
    let ask = await screen.findByRole('alertdialog');
    expect(within(ask).getByText('ترك التغييرات؟')).toBeInTheDocument();
    fireEvent.click(within(ask).getByRole('button', { name: 'إلغاء' }));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
    dialog = screen.getByRole('dialog', { name: 'تعديل فرع' });
    expect(within(dialog).getByLabelText(/الاسم/)).toHaveValue('الفرع الرئيسي الجديد');

    fireEvent.keyDown(within(dialog).getByLabelText(/الاسم/), { key: 'Escape' });
    ask = await screen.findByRole('alertdialog');
    fireEvent.click(within(ask).getByRole('button', { name: 'ترك التغييرات' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  });

  it('an accountant opening /branches sees the 403 page', async () => {
    const { reads } = api([MAIN], { me: 'accountant' });
    open();
    expect(await screen.findByRole('heading', { name: /لا تملك صلاحية/ })).toBeInTheDocument();
    // Only the shell's switch reads the branches, the active ones (decision 74).
    expect(reads.every((query) => query.includes('filter%5Bis_active%5D=1'))).toBe(true);
  });
});

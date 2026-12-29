import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { describe, expect, it } from 'vitest';
import { range } from '@/test/range';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { slowQuestion } from '@/test/closing';
import { meAnswers } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S1-08 Users list (docs/screens/S1.md, PK-02-P4-06), the pattern screen for every list, on the API
// of PK-02-P3-02 mocked as it answers: `GET /api/v1/users` pages, sorts, filters and searches on the
// server; `POST /api/v1/users/{id}/deactivate` and `/activate` answer the user, or 409 `last_owner`
// and `plan_limit_reached`. The server half (a direct deactivate of the registering owner refused with
// `last_owner`) is backend/tests/Feature/Core/UsersTest.php.

type User = {
  id: number;
  name: string;
  email: string;
  phone: string | null;
  is_active: boolean;
  is_owner: boolean;
  two_factor_enabled: boolean;
  last_login_at: string | null;
  role: { id: number; key: string; name_ar: string };
  branch: { id: number; name: string } | null;
};

const ROLES = [
  { id: 1, key: 'owner', name_ar: 'مالك', is_system: true, abilities: [], users_count: 1 },
  { id: 2, key: 'accountant', name_ar: 'محاسب', is_system: true, abilities: [], users_count: 29 },
  { id: 3, key: 'data_entry', name_ar: 'مدخل بيانات', is_system: true, abilities: [], users_count: 0 },
  { id: 4, key: 'viewer', name_ar: 'مشاهد', is_system: true, abilities: [], users_count: 0 },
];

const person = (id: number, extra: Partial<User> = {}): User => ({
  id,
  name: `مستخدم ${String(id).padStart(2, '0')}`,
  email: `user${id}@example.test`,
  phone: null,
  is_active: true,
  is_owner: false,
  two_factor_enabled: false,
  last_login_at: '2026-12-05T08:00:00Z',
  role: { id: 2, key: 'accountant', name_ar: 'محاسب' },
  branch: { id: 1, name: 'الفرع الرئيسي' },
  ...extra,
});

const OWNER = person(1, { name: 'سامر خليل', is_owner: true, two_factor_enabled: true, role: { id: 1, key: 'owner', name_ar: 'مالك' } });

function api(users: User[], { me = meAnswers.owner, maxUsers = Infinity } = {}) {
  const state = { users: users.map((u) => ({ ...u })) };
  const calls: string[] = [];
  const sent: string[] = [];
  const answer = (row: User) => HttpResponse.json({ data: row });
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json(me)),
    http.get('*/api/v1/roles', () => HttpResponse.json({ data: ROLES })),
    http.get('*/api/v1/users', ({ request }) => {
      const url = new URL(request.url);
      calls.push(`${url.pathname}?${url.searchParams.toString()}`);
      const q = url.searchParams;
      let rows = state.users;
      const search = q.get('search');
      if (search) rows = rows.filter((u) => u.name.includes(search) || u.email.includes(search));
      if (q.get('filter[is_active]')) rows = rows.filter((u) => u.is_active === (q.get('filter[is_active]') === '1'));
      if (q.get('filter[role_id]')) rows = rows.filter((u) => String(u.role.id) === q.get('filter[role_id]'));
      const n = Number(q.get('page') ?? '1');
      const per = Number(q.get('per_page') ?? '25');
      return HttpResponse.json({ data: rows.slice((n - 1) * per, n * per), meta: { page: n, per_page: per, total: rows.length } });
    }),
    http.post('*/api/v1/users/:id/deactivate', ({ params }) => {
      sent.push(`deactivate ${String(params.id)}`);
      const row = state.users.find((u) => String(u.id) === params.id)!;
      if (row.is_owner) return HttpResponse.json({ message: 'لا يمكن تعطيل مالك الشركة', code: 'last_owner' }, { status: 409 });
      row.is_active = false;
      return answer(row);
    }),
    http.post('*/api/v1/users/:id/activate', ({ params }) => {
      sent.push(`activate ${String(params.id)}`);
      const row = state.users.find((u) => String(u.id) === params.id)!;
      if (state.users.filter((u) => u.is_active).length >= maxUsers) {
        return HttpResponse.json({ message: 'بلغت حدّ المستخدمين في خطتك', code: 'plan_limit_reached' }, { status: 409 });
      }
      row.is_active = true;
      return answer(row);
    }),
  );
  return { state, calls, sent };
}

function open(path = '/users') {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

const table = () => screen.findByRole('table', { name: 'المستخدمون' });
const bodyRows = (t: HTMLElement) => within(t).getAllByRole('row').filter((row) => row.closest('tbody'));
const rowOf = async (name: string) => (await screen.findByRole('table', { name: 'المستخدمون' })) && bodyRows(screen.getByRole('table', { name: 'المستخدمون' })).find((row) => row.textContent?.includes(name))!;
const openMenu = (row: HTMLElement) => {
  const trigger = within(row).getByRole('button', { name: /^إجراءات/ });
  fireEvent.pointerDown(trigger, { button: 0, ctrlKey: false });
  return screen.findByRole('menu');
};

describe('S1-08 Users list', () => {
  it('given 30 users, 25 rows show, the pager reads "1–25 من 30", and the call was page=1&per_page=25&sort=name', async () => {
    const { calls } = api([OWNER, ...Array.from({ length: 29 }, (_, i) => person(i + 2))]);
    open();
    expect(await screen.findByRole('heading', { level: 1, name: 'المستخدمون' })).toBeInTheDocument();
    expect(bodyRows(await table())).toHaveLength(25);
    expect(screen.getByText(range('1–25', '30'))).toBeInTheDocument();
    expect(calls[0]).toBe('/api/v1/users?page=1&per_page=25&sort=name');
  });

  it("the registering owner's row menu has no تعطيل, and another user's has", async () => {
    api([OWNER, person(2)]);
    open();
    const owner = await rowOf('سامر خليل');
    expect(within(owner).getByText('المالك')).toBeInTheDocument();
    expect(within(owner).queryByRole('button', { name: /^إجراءات/ })).toBeNull();
    const menu = await openMenu((await rowOf('مستخدم 02'))!);
    expect(within(menu).getByRole('menuitem', { name: 'تعطيل' })).toBeInTheDocument();
  });

  it('an accountant opening /users sees the 403 page', async () => {
    const { calls } = api([OWNER], { me: meAnswers.accountant });
    open();
    expect(await screen.findByRole('heading', { name: /لا تملك صلاحية/ })).toBeInTheDocument();
    expect(calls).toEqual([]);
  });

  it('switching a third user on past max_users = 2 shows plan_limit_reached at the top', async () => {
    const { sent } = api([OWNER, person(2), person(3, { is_active: false })], { maxUsers: 2 });
    open();
    const row = (await rowOf('مستخدم 03'))!;
    expect(within(row).getByText('معطَّل')).toBeInTheDocument();
    fireEvent.click(within(await openMenu(row)).getByRole('menuitem', { name: 'تفعيل' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('بلغت حدّ المستخدمين في خطتك');
    expect(sent).toEqual(['activate 3']);
    expect(within((await rowOf('مستخدم 03'))!).getByText('معطَّل')).toBeInTheDocument();
  });

  it('switching a user off asks first, then the badge turns to معطَّل', async () => {
    const { sent } = api([OWNER, person(2)]);
    open();
    const row = (await rowOf('مستخدم 02'))!;
    expect(within(row).getByText('نشط')).toBeInTheDocument();
    fireEvent.click(within(await openMenu(row)).getByRole('menuitem', { name: 'تعطيل' }));
    const dialog = await screen.findByRole('alertdialog');
    expect(dialog).toHaveTextContent('سيُخرج المستخدم من كل جلساته ولن يستطيع الدخول');
    expect(sent).toEqual([]);
    fireEvent.click(within(dialog).getByRole('button', { name: 'تعطيل' }));
    await waitFor(() => expect(within(bodyRows(screen.getByRole('table', { name: 'المستخدمون' }))[1]!).getByText('معطَّل')).toBeInTheDocument());
    expect(sent).toEqual(['deactivate 2']);
  });

  it('a cancelled question keeps its words while it closes and gives the focus back to its own row', async () => {
    api([OWNER, person(2)]);
    open();
    const cancel = slowQuestion();
    fireEvent.click(within(await openMenu((await rowOf('مستخدم 02'))!)).getByRole('menuitem', { name: 'تعطيل' }));
    await cancel('مستخدم 02');
    await waitFor(async () => expect(await rowOf('مستخدم 02')).toHaveFocus());
  });

  it('the columns show the role, branch, two-factor and last sign-in', async () => {
    api([OWNER, person(2, { branch: null, last_login_at: null })]);
    open();
    const owner = (await rowOf('سامر خليل'))!;
    expect(within(owner).getByText('مالك')).toBeInTheDocument();
    expect(within(owner).getByText('الفرع الرئيسي')).toBeInTheDocument();
    expect(within(owner).getByText('مفعّل')).toBeInTheDocument();
    expect(within(owner).getByText('user1@example.test').closest('[dir="ltr"]')).not.toBeNull();
    expect(within((await rowOf('مستخدم 02'))!).getByText('غير مفعّل')).toBeInTheDocument();
  });

  it('the filters live in the address and are sent', async () => {
    const { calls } = api([OWNER, person(2), person(3, { is_active: false })]);
    open('/users?filter[is_active]=0&filter[role_id]=2&search=user');
    expect(bodyRows(await table())).toHaveLength(1);
    expect(calls[0]).toBe('/api/v1/users?page=1&per_page=25&sort=name&filter%5Bis_active%5D=0&filter%5Brole_id%5D=2&search=user');
    expect(screen.getAllByRole('button', { name: 'مسح التصفية' }).length).toBeGreaterThan(0);
  });

  it('a search with no match says so and offers مسح التصفية', async () => {
    api([OWNER]);
    const router = open('/users?search=zzz');
    expect(await screen.findByText('لا يوجد مستخدمون بهذا البحث')).toBeInTheDocument();
    const clear = screen.getAllByRole('button', { name: 'مسح التصفية' });
    fireEvent.click(clear[clear.length - 1]!);
    await waitFor(() => expect(router.state.location.search).toBe(''));
    expect(await rowOf('سامر خليل')).toBeTruthy();
  });

  it('a row opens S1-09, and مستخدم جديد opens /users/new', async () => {
    api([OWNER, person(2)]);
    const router = open();
    expect(await screen.findByRole('link', { name: 'مستخدم جديد' })).toHaveAttribute('href', '/users/new');
    fireEvent.click((await rowOf('مستخدم 02'))!);
    await waitFor(() => expect(router.state.location.pathname).toBe('/users/2/edit'));
  });

  it('Up and Down move between rows, Enter opens one, Shift+F10 opens its menu', async () => {
    api([OWNER, person(2), person(3)]);
    const router = open();
    const rows = bodyRows(await table());
    rows[0]!.focus();
    fireEvent.keyDown(rows[0]!, { key: 'ArrowDown' });
    expect(rows[1]).toHaveFocus();
    fireEvent.keyDown(rows[1]!, { key: 'ArrowDown' });
    fireEvent.keyDown(rows[2]!, { key: 'ArrowDown' });
    expect(rows[2]).toHaveFocus();
    fireEvent.keyDown(rows[2]!, { key: 'ArrowUp' });
    expect(rows[1]).toHaveFocus();
    fireEvent.keyDown(rows[1]!, { key: 'F10', shiftKey: true });
    expect(within(await screen.findByRole('menu')).getByRole('menuitem', { name: 'تعطيل' })).toBeInTheDocument();
    fireEvent.keyDown(screen.getByRole('menu'), { key: 'Escape' });
    await waitFor(() => expect(screen.queryByRole('menu')).toBeNull());
    await waitFor(() => expect(rows[1]).toHaveFocus());
    fireEvent.keyDown(rows[1]!, { key: 'Enter' });
    await waitFor(() => expect(router.state.location.pathname).toBe('/users/2/edit'));
  });

  it('a read-only company hides مستخدم جديد and the row menu, and the list still reads', async () => {
    api([OWNER, person(2)], { me: { data: { ...meAnswers.owner.data, read_only: true } } });
    open();
    expect(await rowOf('مستخدم 02')).toBeTruthy();
    expect(screen.queryByRole('link', { name: 'مستخدم جديد' })).toBeNull();
    expect(screen.queryByRole('button', { name: /^إجراءات/ })).toBeNull();
  });

  it('the next step of F2 links to the opening-balance import', async () => {
    api([OWNER]);
    open();
    await rowOf('سامر خليل');
    expect(screen.getByRole('link', { name: 'الخطوة التالية: استيراد الأرصدة الافتتاحية' })).toHaveAttribute('href', '/import');
  });
});

import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { meAnswers } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S1-09 User form (docs/screens/S1.md, PK-02-P4-07), the pattern screen for every simple form, on the
// API of PK-02-P3-02 mocked as it answers: `POST /api/v1/users` 201 or 422 (`email_taken`,
// `password_weak`), `PUT /api/v1/users/{id}` the user or 409 `last_owner`, `DELETE …/two-factor`, and
// the switches of S1-08. The server halves (the audit row without a password, the phone's session ended
// by a new password, a PUT changing the founder's role refused) are backend/tests/Feature/Core/UsersTest.php.

type User = {
  id: number;
  name: string;
  email: string;
  phone: string | null;
  is_active: boolean;
  is_owner: boolean;
  two_factor_enabled: boolean;
  last_login_at: string | null;
  email_verified_at: string | null;
  role: { id: number; key: string; name_ar: string };
  branch: { id: number; name: string } | null;
};

const ROLES = [
  {
    id: 1,
    key: 'owner',
    name_ar: 'مالك',
    is_system: true,
    abilities: [],
    users_count: 1,
  },
  {
    id: 2,
    key: 'accountant',
    name_ar: 'محاسب',
    is_system: true,
    abilities: [],
    users_count: 1,
  },
  {
    id: 3,
    key: 'data_entry',
    name_ar: 'مدخل بيانات',
    is_system: true,
    abilities: [],
    users_count: 0,
  },
  {
    id: 4,
    key: 'viewer',
    name_ar: 'مشاهد',
    is_system: true,
    abilities: [],
    users_count: 0,
  },
];
const MAIN = { id: 1, name: 'الفرع الرئيسي' };

// The signed-in owner, on the company's default branch since registration (decision 59).
const ME = {
  data: {
    ...meAnswers.owner.data,
    user: { ...meAnswers.owner.data.user, branch_id: 1, branch: MAIN },
  },
};

const FOUNDER: User = {
  id: 1,
  name: 'سامر خليل',
  email: 'owner@example.test',
  phone: '0599000000',
  is_active: true,
  is_owner: true,
  two_factor_enabled: false,
  last_login_at: '2026-12-05T08:00:00Z',
  email_verified_at: '2026-11-01T08:00:00Z',
  role: { id: 1, key: 'owner', name_ar: 'مالك' },
  branch: MAIN,
};
const LAYLA: User = {
  id: 2,
  name: 'ليلى حداد',
  email: 'layla@example.test',
  phone: null,
  is_active: true,
  is_owner: false,
  two_factor_enabled: true,
  last_login_at: null,
  email_verified_at: null,
  role: { id: 2, key: 'accountant', name_ar: 'محاسب' },
  branch: MAIN,
};

function api(users: User[] = [FOUNDER, LAYLA]) {
  const state = { users: users.map((u) => ({ ...u })) };
  const sent: {
    method: string;
    path: string;
    body?: Record<string, unknown>;
  }[] = [];
  const answer = (row: User, status = 200) => HttpResponse.json({ data: row }, { status });
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json(ME)),
    http.get('*/api/v1/roles', () => HttpResponse.json({ data: ROLES })),
    http.get('*/api/v1/users', () =>
      HttpResponse.json({
        data: state.users,
        meta: { page: 1, per_page: 25, total: state.users.length },
      }),
    ),
    http.get('*/api/v1/users/:id', ({ params }) => {
      const row = state.users.find((u) => String(u.id) === params.id);
      return row ? answer(row) : HttpResponse.json({ message: 'غير موجود', code: 'not_found' }, { status: 404 });
    }),
    http.post('*/api/v1/users', async ({ request }) => {
      const body = (await request.json()) as Record<string, unknown>;
      sent.push({ method: 'POST', path: '/api/v1/users', body });
      if (body.email === 'taken@example.test') {
        return HttpResponse.json(
          {
            message: 'البريد مستخدم',
            code: 'email_taken',
            errors: { email: ['هذا البريد مستخدم من قبل'] },
          },
          { status: 422 },
        );
      }
      const role = ROLES.find((r) => r.id === body.role_id)!;
      const row: User = {
        id: 3,
        name: String(body.name),
        email: String(body.email),
        phone: (body.phone as string | null) ?? null,
        is_active: true,
        is_owner: false,
        two_factor_enabled: false,
        last_login_at: null,
        email_verified_at: null,
        role: { id: role.id, key: role.key, name_ar: role.name_ar },
        branch: body.branch_id === 1 ? MAIN : null,
      };
      state.users.push(row);
      return answer(row, 201);
    }),
    http.put('*/api/v1/users/:id', async ({ params, request }) => {
      const body = (await request.json()) as Record<string, unknown>;
      sent.push({
        method: 'PUT',
        path: `/api/v1/users/${String(params.id)}`,
        body,
      });
      const row = state.users.find((u) => String(u.id) === params.id)!;
      if (row.is_owner) return HttpResponse.json({ message: 'لا يتغير دور مالك الشركة', code: 'last_owner' }, { status: 409 });
      row.name = String(body.name);
      return answer(row);
    }),
    http.post('*/api/v1/users/:id/deactivate', ({ params }) => {
      sent.push({
        method: 'POST',
        path: `/api/v1/users/${String(params.id)}/deactivate`,
      });
      const row = state.users.find((u) => String(u.id) === params.id)!;
      row.is_active = false;
      return answer(row);
    }),
    http.delete('*/api/v1/users/:id/two-factor', ({ params }) => {
      sent.push({
        method: 'DELETE',
        path: `/api/v1/users/${String(params.id)}/two-factor`,
      });
      const row = state.users.find((u) => String(u.id) === params.id)!;
      row.two_factor_enabled = false;
      return answer(row);
    }),
  );
  return { state, sent };
}

function open(path: string) {
  const router = createMemoryRouter(createRoutes(), {
    initialEntries: ['/users', path],
    initialIndex: 1,
  });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

const label = (name: string) => new RegExp(`^${name}`);
const field = (name: string) => screen.findByLabelText(label(name), { selector: 'input' });
const type = async (name: string, value: string) => fireEvent.change(await field(name), { target: { value } });
const save = () => fireEvent.click(screen.getAllByRole('button', { name: 'حفظ' })[0]!);

async function fillNew(email: string) {
  await type('الاسم', 'سلمى يوسف');
  await type('البريد الإلكتروني', email);
  await type('الهاتف', '0599123456');
  await type('كلمة المرور', 'Sunrise2026x');
  await type('تأكيد كلمة المرور', 'Sunrise2026x');
}

describe('S1-09 User form', () => {
  it('Given an email used in another company, when the owner saves a new user, then it is refused with email_taken beside the email and every other value stays in the form', async () => {
    const { sent } = api();
    open('/users/new');
    expect(await screen.findByRole('heading', { level: 1, name: 'مستخدم جديد' })).toBeInTheDocument();
    // An empty form opens with the focus on the name (part 4).
    await waitFor(() => expect(document.activeElement).toBe(screen.getByLabelText(label('الاسم'), { selector: 'input' })));
    await fillNew('taken@example.test');
    save();

    const email = await field('البريد الإلكتروني');
    await waitFor(() => expect(email).toHaveAttribute('aria-invalid', 'true'));
    expect(email).toHaveAccessibleDescription(expect.stringContaining('هذا البريد مستخدم من قبل'));
    expect(await screen.findByText('لم يُحفظ المستخدم: صحّح الحقول المعلَّمة ثم احفظ')).toBeInTheDocument();
    // The summary moves the focus to the field in error, and every typed value stays.
    await waitFor(() => expect(document.activeElement).toBe(email));
    expect(email).toHaveValue('taken@example.test');
    expect(await field('الاسم')).toHaveValue('سلمى يوسف');
    expect(await field('الهاتف')).toHaveValue('0599123456');
    expect(screen.getByRole('combobox', { name: 'الدور' })).toHaveTextContent('مشاهد');
    expect(sent).toHaveLength(1);
  });

  it('Given the registering owner, when the form opens, then the role field is disabled, and a PUT that changes role_id is refused with last_owner', async () => {
    const { sent } = api();
    const router = open('/users/1/edit');
    expect(await screen.findByRole('heading', { level: 1, name: 'سامر خليل' })).toBeInTheDocument();
    const role = await screen.findByRole('combobox', { name: 'الدور' });
    expect(role).toBeDisabled();
    expect(role).toHaveTextContent('مالك');
    expect(screen.getByText('لا يتغير دور مالك الشركة')).toBeInTheDocument();
    // The founder is never switched off (S1-08), so the form offers no "تعطيل".
    expect(screen.queryByRole('button', { name: 'تعطيل' })).not.toBeInTheDocument();

    // The server's own refusal is said at the top, and the form stays with its values.
    await type('الاسم', 'سامر خليل الأحمد');
    save();
    expect(
      await screen.findByText('لا يتغير دور مالك الشركة', {
        selector: '[role="alert"] *, [role="alert"]',
      }),
    ).toBeInTheDocument();
    expect(sent.map((s) => s.method)).toEqual(['PUT']);
    expect(sent[0]!.body).toMatchObject({ role_id: 1 });
    expect(router.state.location.pathname).toBe('/users/1/edit');
    expect(await field('الاسم')).toHaveValue('سامر خليل الأحمد');
  });

  it('Given valid values, when the owner saves a new user, then the answer is 201, S1-08 shows the user, and the audit row has no password in new_values', async () => {
    const { sent } = api();
    const router = open('/users/new');
    await screen.findByRole('heading', { level: 1, name: 'مستخدم جديد' });
    // The defaults of part 2: the viewer role and the company's default branch.
    expect(await screen.findByRole('combobox', { name: 'الدور' })).toHaveTextContent('مشاهد');
    expect(screen.getByRole('combobox', { name: 'الفرع الافتراضي' })).toHaveTextContent('الفرع الرئيسي');
    await fillNew('salma@example.test');
    save();

    await waitFor(() => expect(router.state.location.pathname).toBe('/users'));
    expect(sent[0]!.body).toEqual({
      name: 'سلمى يوسف',
      email: 'salma@example.test',
      phone: '0599123456',
      role_id: 4,
      branch_id: 1,
      password: 'Sunrise2026x',
      password_confirmation: 'Sunrise2026x',
    });
    expect(await screen.findByText('تمت إضافة المستخدم')).toBeInTheDocument();
    expect(await screen.findByRole('cell', { name: /سلمى يوسف/ })).toBeInTheDocument();
  });

  it("Given a user signed in on a phone, when the owner sets them a new password, then the phone's session ends on its next call", async () => {
    const { sent } = api();
    const router = open('/users/2/edit');
    await screen.findByRole('heading', { level: 1, name: 'ليلى حداد' });
    // On edit the password stays unless "تعيين كلمة مرور جديدة" opens its two fields.
    expect(screen.queryByLabelText(label('كلمة المرور'), { selector: 'input' })).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'تعيين كلمة مرور جديدة' }));
    // A weak password is refused before sending (SB-07).
    await type('كلمة المرور', 'short');
    await type('تأكيد كلمة المرور', 'short');
    save();
    expect(await field('كلمة المرور')).toHaveAttribute('aria-invalid', 'true');
    expect(sent).toHaveLength(0);

    await type('كلمة المرور', 'NewPass2026x');
    await type('تأكيد كلمة المرور', 'NewPass2026x');
    save();
    await waitFor(() => expect(router.state.location.pathname).toBe('/users'));
    expect(sent[0]).toMatchObject({
      method: 'PUT',
      path: '/api/v1/users/2',
      body: {
        password: 'NewPass2026x',
        password_confirmation: 'NewPass2026x',
        role_id: 2,
        branch_id: 1,
      },
    });
    expect(await screen.findByText('تم الحفظ')).toBeInTheDocument();
  });

  it('Escape asks before leaving a changed form', async () => {
    api();
    const router = open('/users/2/edit');
    await screen.findByRole('heading', { level: 1, name: 'ليلى حداد' });
    const name = await field('الاسم');
    await type('الاسم', 'ليلى حداد الجديدة');
    fireEvent.keyDown(name, { key: 'Escape' });

    const dialog = await screen.findByRole('alertdialog');
    expect(within(dialog).getByText('ترك التغييرات؟')).toBeInTheDocument();
    // "إلغاء" in the dialog keeps the form and what was typed.
    fireEvent.click(within(dialog).getByRole('button', { name: 'إلغاء' }));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
    expect(router.state.location.pathname).toBe('/users/2/edit');
    expect(await field('الاسم')).toHaveValue('ليلى حداد الجديدة');

    fireEvent.keyDown(await field('الاسم'), { key: 'Escape' });
    fireEvent.click(
      within(await screen.findByRole('alertdialog')).getByRole('button', {
        name: 'ترك التغييرات',
      }),
    );
    await waitFor(() => expect(router.state.location.pathname).toBe('/users'));
  });

  it("the browser's back button asks before leaving a changed form (decision 93)", async () => {
    api();
    const router = open('/users/2/edit');
    await screen.findByRole('heading', { level: 1, name: 'ليلى حداد' });
    await type('الاسم', 'ليلى حداد الجديدة');
    await act(() => router.navigate(-1));
    const dialog = await screen.findByRole('alertdialog');
    expect(within(dialog).getByText('ترك التغييرات؟')).toBeInTheDocument();
    expect(router.state.location.pathname).toBe('/users/2/edit');
    fireEvent.click(within(dialog).getByRole('button', { name: 'ترك التغييرات' }));
    await waitFor(() => expect(router.state.location.pathname).toBe('/users'));
  });

  it('Escape on an unchanged form goes back to the list at once', async () => {
    api();
    const router = open('/users/2/edit');
    await screen.findByRole('heading', { level: 1, name: 'ليلى حداد' });
    fireEvent.keyDown(await field('الاسم'), { key: 'Escape' });
    await waitFor(() => expect(router.state.location.pathname).toBe('/users'));
    expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
  });

  it('Ctrl+S saves from any field', async () => {
    const { sent } = api();
    const router = open('/users/2/edit');
    await screen.findByRole('heading', { level: 1, name: 'ليلى حداد' });
    await type('الهاتف', '0599777777');
    fireEvent.keyDown(await field('الهاتف'), { key: 's', ctrlKey: true });
    await waitFor(() => expect(router.state.location.pathname).toBe('/users'));
    expect(sent[0]).toMatchObject({
      method: 'PUT',
      body: { phone: '0599777777' },
    });
    expect(sent[0]!.body).not.toHaveProperty('password');
  });

  it('switches a user off after asking, and resets two-factor after asking, each updating in place', async () => {
    const { sent } = api();
    open('/users/2/edit');
    await screen.findByRole('heading', { level: 1, name: 'ليلى حداد' });
    const security = screen.getByRole('group', { name: 'الأمان والحالة' });
    expect(within(security).getByText('نشط')).toBeInTheDocument();
    expect(within(security).getByText('مفعّل')).toBeInTheDocument();
    expect(within(security).getByText('لم يدخل بعد')).toBeInTheDocument();

    fireEvent.click(within(security).getByRole('button', { name: 'تعطيل' }));
    fireEvent.click(
      within(await screen.findByRole('alertdialog')).getByRole('button', {
        name: 'تعطيل',
      }),
    );
    expect(await within(security).findByText('معطَّل')).toBeInTheDocument();
    expect(within(security).getByRole('button', { name: 'تفعيل' })).toBeInTheDocument();

    fireEvent.click(
      within(security).getByRole('button', {
        name: 'إعادة ضبط التحقق الثنائي',
      }),
    );
    fireEvent.click(
      within(await screen.findByRole('alertdialog')).getByRole('button', {
        name: 'إعادة الضبط',
      }),
    );
    expect(await within(security).findByText('غير مفعّل')).toBeInTheDocument();
    expect(
      within(security).queryByRole('button', {
        name: 'إعادة ضبط التحقق الثنائي',
      }),
    ).not.toBeInTheDocument();
    expect(sent.map((s) => `${s.method} ${s.path}`)).toEqual(['POST /api/v1/users/2/deactivate', 'DELETE /api/v1/users/2/two-factor']);
  });

  it("a second owner sees the founder's email locked, no password section and no two-factor reset (decision 51)", async () => {
    api([{ ...FOUNDER, two_factor_enabled: true }, LAYLA]);
    server.use(http.get('*/api/v1/me', () => HttpResponse.json({ data: { ...ME.data, user: { ...ME.data.user, id: 5, name: 'رنا عيسى', is_owner: false } } })));
    open('/users/1/edit');
    await screen.findByRole('heading', { level: 1, name: 'سامر خليل' });
    expect(await field('البريد الإلكتروني')).toHaveAttribute('readonly');
    expect(screen.getByText('لا يغيّر بريد مالك الشركة وكلمة مروره إلا هو')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'تعيين كلمة مرور جديدة' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'إعادة ضبط التحقق الثنائي' })).not.toBeInTheDocument();
  });

  it("the branch select offers the active branches and keeps the edited user's switched-off branch (decision 59)", async () => {
    const OLD = { id: 4, name: 'الخليل' };
    api([FOUNDER, { ...LAYLA, branch: OLD }]);
    server.use(
      http.get('*/api/v1/branches', () =>
        HttpResponse.json({
          data: [
            { id: 1, code: 'MAIN', name: 'الفرع الرئيسي', address: null, phone: null, is_default: true, is_active: true },
            { id: 2, code: 'RAM', name: 'رام الله', address: null, phone: null, is_default: false, is_active: true },
          ],
          meta: { page: 1, per_page: 100, total: 2 },
        }),
      ),
    );
    open('/users/2/edit');
    const branch = await screen.findByRole('combobox', { name: 'الفرع الافتراضي' });
    expect(branch).toHaveTextContent('الخليل');
    fireEvent.keyDown(branch, { key: 'Enter' });
    expect(screen.getAllByRole('option').map((option) => option.textContent)).toEqual(['بدون فرع', 'الفرع الرئيسي', 'رام الله', 'الخليل']);
  });

  it('a user of another company shows the 404 page', async () => {
    api();
    open('/users/99/edit');
    expect(await screen.findByRole('heading', { name: 'الصفحة غير موجودة' })).toBeInTheDocument();
  });
});

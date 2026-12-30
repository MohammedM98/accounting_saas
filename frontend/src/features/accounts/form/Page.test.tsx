import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeAll, describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { meAnswers, type MeAnswer } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S2-02 Account form (docs/screens/S2.md, PK-04-P4-02), on the API of PK-04-P3-02 and P3-03 mocked
// as it answers: `GET /api/v1/accounts/{id}` the account with its `parent`, `POST` 201 and `PUT` the
// account, or 422 with `account_code_taken`, `invalid_parent` or `account_currency_not_allowed` on
// their fields; `GET /api/v1/currencies` the company's currencies (decision 88). The server halves
// (a code of another company is no clash, the refusals themselves) are
// backend/tests/Feature/Accounting/AccountsTest.php. An account with a booked line answers `has_postings`
// true, and a PUT that changes its type, group flag, nature or currency 409 `account_has_postings`
// (V-03, PK-05-P3-09); the server half is in AccountsTest.php too.

beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});

type Account = {
  id: number;
  parent_id: number | null;
  code: string;
  name_ar: string;
  name_en: string | null;
  type: string;
  normal_balance: string;
  is_group: boolean;
  level: number;
  currency: { id: number; code: string } | null;
  system_key: string | null;
  is_active: boolean;
  has_postings: boolean;
};

const acc = (id: number, parent_id: number | null, code: string, name_ar: string, type: string, is_group: boolean, extra: Partial<Account> = {}): Account => ({
  id,
  parent_id,
  code,
  name_ar,
  name_en: null,
  type,
  normal_balance: type === 'asset' || type === 'expense' ? 'debit' : 'credit',
  is_group,
  level: 1,
  currency: null,
  system_key: null,
  is_active: true,
  has_postings: false,
  ...extra,
});

// A part of the seeded chart (backend/database/data/chart_of_accounts_ps.php), and a revenue account
// limited to USD, which only bad data or a direct API call leaves behind.
const CHART: Account[] = [
  acc(1, null, '1', 'الأصول', 'asset', true),
  acc(2, 1, '11', 'الأصول المتداولة', 'asset', true),
  acc(3, 2, '1101', 'الصندوق الرئيسي', 'asset', false, { has_postings: true }),
  acc(4, 2, '1102', 'ذمم العملاء', 'asset', false, { system_key: 'receivables' }),
  acc(5, 2, '1110', 'البنوك', 'asset', true),
  acc(6, 2, '1100', 'نقدية', 'asset', false),
  acc(7, null, '2', 'الخصوم', 'liability', true),
  acc(8, null, '3', 'حقوق الملكية', 'equity', true),
  acc(9, null, '4', 'الإيرادات', 'revenue', true),
  acc(10, 9, '4101', 'المبيعات', 'revenue', false, { currency: { id: 2, code: 'USD' } }),
  acc(11, null, '5', 'المصروفات', 'expense', true),
];

const CURRENCIES = [
  { id: 1, code: 'ILS', name_ar: 'شيكل إسرائيلي', is_base: true, is_active: true },
  { id: 2, code: 'USD', name_ar: 'دولار أمريكي', is_base: false, is_active: true },
  { id: 3, code: 'JOD', name_ar: 'دينار أردني', is_base: false, is_active: true },
];

const POSTINGS = 'للحساب حركات مرحَّلة، فلا يمكن تغيير نوعه أو عملته أو جعله رئيسياً';

const refused = (code: string, field: string, message: string) => HttpResponse.json({ message, code, errors: { [field]: [message] } }, { status: 422 });

function api({ me = 'accountant' as MeAnswer } = {}) {
  const state = { accounts: CHART.map((a) => ({ ...a })) };
  const sent: { method: string; path: string; body: Record<string, unknown> }[] = [];
  const find = (id: unknown) => state.accounts.find((a) => String(a.id) === String(id));
  const withParent = (a: Account) => {
    const parent = find(a.parent_id);
    const children_count = state.accounts.filter((c) => c.parent_id === a.id).length;
    return { ...a, children_count, parent: parent ? { id: parent.id, code: parent.code, name_ar: parent.name_ar } : null };
  };
  // The server's own checks of PK-04-P3-03, as far as these examples need them.
  const check = (body: Record<string, unknown>, self: number | null) => {
    if (state.accounts.some((a) => a.code === body.code && a.id !== self)) return refused('account_code_taken', 'code', 'رمز الحساب مستخدم');
    const parent = find(body.parent_id);
    if (parent && (!parent.is_group || parent.type !== body.type)) return refused('invalid_parent', 'parent_id', 'الحساب الأب غير صالح');
    if (body.currency_id !== null && !['asset', 'liability'].includes(String(body.type))) return refused('account_currency_not_allowed', 'currency_id', 'لا يُقيَّد بعملة إلا حساب أصول أو خصوم');
    return null;
  };
  const write = (row: Account, body: Record<string, unknown>) => {
    const currency = CURRENCIES.find((c) => c.id === body.currency_id);
    Object.assign(row, {
      parent_id: body.parent_id,
      code: body.code,
      name_ar: body.name_ar,
      name_en: body.name_en,
      type: body.type,
      normal_balance: body.normal_balance,
      is_group: body.is_group,
      currency: currency ? { id: currency.id, code: currency.code } : null,
    });
    return row;
  };
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json(meAnswers[me])),
    http.get('*/api/v1/currencies', () => HttpResponse.json({ data: CURRENCIES, meta: { page: 1, per_page: 100, total: CURRENCIES.length } })),
    http.get('*/api/v1/accounts', ({ request }) => {
      const q = new URL(request.url).searchParams;
      const search = q.get('search');
      const parent = q.get('filter[parent_id]');
      let rows = state.accounts.filter((a) => parent === null || String(a.parent_id) === parent);
      if (search) rows = rows.filter((a) => a.name_ar.includes(search) || a.code.startsWith(search));
      if (q.get('filter[is_group]')) rows = rows.filter((a) => a.is_group === (q.get('filter[is_group]') === '1'));
      if (q.get('filter[is_active]')) rows = rows.filter((a) => a.is_active === (q.get('filter[is_active]') === '1'));
      const data = rows.map((a) => ({ ...a, path: null, is_control: false, children_count: state.accounts.filter((c) => c.parent_id === a.id).length }));
      return HttpResponse.json({ data, meta: { page: 1, per_page: Number(q.get('per_page')), total: data.length, currency_code: 'ILS' } });
    }),
    http.get('*/api/v1/accounts/:id', ({ params }) => {
      const row = find(params.id);
      return row ? HttpResponse.json({ data: withParent(row) }) : HttpResponse.json({ message: 'غير موجود', code: 'not_found' }, { status: 404 });
    }),
    http.post('*/api/v1/accounts', async ({ request }) => {
      const body = (await request.json()) as Record<string, unknown>;
      sent.push({ method: 'POST', path: '/api/v1/accounts', body });
      const no = check(body, null);
      if (no) return no;
      const row = write(acc(100 + state.accounts.length, null, '', '', 'asset', false), body);
      state.accounts.push(row);
      return HttpResponse.json({ data: withParent(row) }, { status: 201 });
    }),
    http.put('*/api/v1/accounts/:id', async ({ params, request }) => {
      const body = (await request.json()) as Record<string, unknown>;
      sent.push({ method: 'PUT', path: `/api/v1/accounts/${String(params.id)}`, body });
      const row = find(params.id)!;
      // V-03: a booked line fixes the nature.
      const nature = body.type !== row.type || body.is_group !== row.is_group || body.normal_balance !== row.normal_balance || body.currency_id !== (row.currency?.id ?? null);
      if (row.has_postings && nature) return HttpResponse.json({ message: POSTINGS, code: 'account_has_postings' }, { status: 409 });
      return check(body, row.id) ?? HttpResponse.json({ data: withParent(write(row, body)) });
    }),
  );
  return { state, sent };
}

/** Opens `path`, after S2-01 at `tree`; `fromTree` is the history state S2-01 opens the form with. */
function open(path: string, { tree = '/accounts?filter%5Bis_active%5D=1', fromTree = false } = {}) {
  const [pathname, search = ''] = path.split('?');
  const entry = { pathname, search: search && `?${search}`, state: fromTree ? { fromTree: true } : null };
  const router = createMemoryRouter(createRoutes(), { initialEntries: [tree, entry], initialIndex: 1 });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

const label = (name: string) => new RegExp(`^${name}`);
const input = (name: string) => screen.findByLabelText(label(name), { selector: 'input' });
const select = (name: string) => screen.findByRole('combobox', { name: label(name) });
const type = async (name: string, value: string) => fireEvent.change(await input(name), { target: { value } });
const save = () => fireEvent.click(screen.getAllByRole('button', { name: 'حفظ' })[0]!);
const heading = (name: string) => screen.findByRole('heading', { level: 1, name });
/** Types into the parent picker and picks the row of that name. */
async function pickParent(name: string) {
  const box = await input('الحساب الأب');
  fireEvent.change(box, { target: { value: name } });
  fireEvent.click(await screen.findByRole('option', { name: new RegExp(name) }, { timeout: 3000 }));
}
async function choose(name: string, option: string) {
  fireEvent.click(await select(name));
  fireEvent.click(await screen.findByRole('option', { name: option }));
}

describe('S2-02 Account form', () => {
  it('Given an account 1100, when the accountant saves a second 1100, then it is refused with account_code_taken beside the code, and an account 1100 in another company does not matter', async () => {
    // Another company's 1100 is the server's half (AccountsTest, V-01); here the company's own 1100 is refused.
    const { sent } = api();
    const router = open('/accounts/new?parent_id=2');
    expect(await heading('حساب جديد')).toBeInTheDocument();
    // A form opened with its parent starts on the code (part 4).
    await waitFor(async () => expect(document.activeElement).toBe(await input('رمز الحساب')));
    await type('رمز الحساب', '1100');
    await type('اسم الحساب', 'صندوق الفرع');
    save();

    const code = await input('رمز الحساب');
    await waitFor(() => expect(code).toHaveAttribute('aria-invalid', 'true'));
    expect(code).toHaveAccessibleDescription(expect.stringContaining('رمز الحساب مستخدم'));
    expect(await screen.findByText('لم يُحفظ الحساب: صحّح الحقول المعلَّمة ثم احفظ')).toBeInTheDocument();
    await waitFor(() => expect(document.activeElement).toBe(code));
    expect(code).toHaveValue('1100');
    expect(await input('اسم الحساب')).toHaveValue('صندوق الفرع');
    expect(sent).toHaveLength(1);
    expect(sent[0]!.body).toEqual({ parent_id: 2, type: 'asset', code: '1100', name_ar: 'صندوق الفرع', name_en: null, is_group: false, normal_balance: 'debit', currency_id: null });
    expect(router.state.location.pathname).toBe('/accounts/new');
  });

  it('Given a revenue group as parent, when an asset account is saved under it, then it is refused with invalid_parent', async () => {
    const { state, sent } = api();
    open('/accounts/new');
    await heading('حساب جديد');
    // With no parent in the address the form starts on the parent (part 4).
    await waitFor(async () => expect(document.activeElement).toBe(await input('الحساب الأب')));
    await choose('النوع', 'أصول');
    await pickParent('الإيرادات');
    // The parent sets the type and locks it, so the form itself never sends an asset under revenue.
    const kind = await select('النوع');
    await waitFor(() => expect(kind).toHaveTextContent('إيرادات'));
    expect(kind).toBeDisabled();
    // The nature follows the type (part 2), and a revenue account takes no currency (V-03).
    expect(await select('الطبيعة')).toHaveTextContent('دائن');
    expect(screen.queryByRole('combobox', { name: label('العملة') })).not.toBeInTheDocument();

    // The server's own refusal (the group made final by another user meanwhile) is said beside the parent.
    state.accounts.find((a) => a.id === 9)!.is_group = false;
    await type('رمز الحساب', '4102');
    await type('اسم الحساب', 'إيرادات أخرى');
    save();
    const parent = await input('الحساب الأب');
    await waitFor(() => expect(parent).toHaveAttribute('aria-invalid', 'true'));
    expect(parent).toHaveAccessibleDescription(expect.stringContaining('الحساب الأب غير صالح'));
    await waitFor(() => expect(document.activeElement).toBe(parent));
    expect(sent[0]!.body).toMatchObject({ parent_id: 9, type: 'revenue', normal_balance: 'credit', currency_id: null });
  });

  it('Given an account with a posted line, when the form opens, then type, group, normal balance and currency are disabled, and a PUT that changes type is refused with account_has_postings', async () => {
    // The direct PUT that changes `type` is the server's half (AccountsTest, V-03); the screen cannot send one.
    const { sent } = api();
    open('/accounts/3/edit');
    expect(await heading('1101 الصندوق الرئيسي')).toBeInTheDocument();
    expect(screen.getByText('للحساب حركات مرحَّلة، فلا تتغير طبيعته')).toBeInTheDocument();
    expect(await select('النوع')).toBeDisabled();
    expect(await select('الطبيعة')).toBeDisabled();
    expect(await select('العملة')).toBeDisabled();
    expect(screen.getByRole('switch', { name: label('حساب رئيسي') })).toBeDisabled();
    // The parent picker offers only groups of its type, so a new parent never changes the type.
    expect(await input('الحساب الأب')).toBeEnabled();
    // The code and names stay open, and a save sends the nature as it is.
    expect(await input('رمز الحساب')).toBeEnabled();
    await type('اسم الحساب', 'الصندوق العام');
    save();
    expect(await screen.findByText(/حُفظ الحساب .الصندوق العام/)).toBeInTheDocument();
    expect(sent[0]).toMatchObject({ method: 'PUT', path: '/api/v1/accounts/3', body: { type: 'asset', is_group: false, normal_balance: 'debit', currency_id: null, name_ar: 'الصندوق العام' } });
  });

  it('a line posted after the form opened: a changed nature is refused with account_has_postings, said at the top, and the form keeps what was typed', async () => {
    const { state, sent } = api();
    open('/accounts/6/edit');
    expect(await heading('1100 نقدية')).toBeInTheDocument();
    expect(screen.queryByText('للحساب حركات مرحَّلة، فلا تتغير طبيعته')).toBeNull();
    // Another user posts on the account meanwhile.
    state.accounts.find((a) => a.id === 6)!.has_postings = true;
    await choose('العملة', 'USD — دولار أمريكي');
    save();
    expect(await screen.findByText(POSTINGS)).toBeInTheDocument();
    expect(sent).toHaveLength(1);
    expect(sent[0]!.body).toMatchObject({ currency_id: 2 });
    expect(await select('العملة')).toHaveTextContent('USD');
  });

  it('Given a revenue account limited to USD, when it is saved, then it is refused with account_currency_not_allowed', async () => {
    const { sent } = api();
    open('/accounts/10/edit');
    expect(await heading('4101 المبيعات')).toBeInTheDocument();
    // A currency kept on a revenue account stays in sight, so it can be cleared (V-03).
    const currency = await select('العملة');
    expect(currency).toHaveTextContent('USD');
    save();
    await waitFor(() => expect(currency).toHaveAttribute('aria-invalid', 'true'));
    expect(currency).toHaveAccessibleDescription(expect.stringContaining('لا يُقيَّد بعملة إلا حساب أصول أو خصوم'));
    expect(sent[0]).toMatchObject({ method: 'PUT', path: '/api/v1/accounts/10', body: { type: 'revenue', currency_id: 2 } });

    // "أي عملة" clears it, the select leaves with it, and the save goes through.
    await choose('العملة', 'أي عملة');
    await waitFor(() => expect(screen.queryByRole('combobox', { name: label('العملة') })).not.toBeInTheDocument());
    save();
    await waitFor(() => expect(sent).toHaveLength(2));
    expect(sent[1]!.body).toMatchObject({ currency_id: null });
  });

  it('Given the URL has parent_id of "الأصول المتداولة", when the form opens, then the type is asset and cannot be changed', async () => {
    api();
    open('/accounts/new?parent_id=2');
    await heading('حساب جديد');
    expect(await input('الحساب الأب')).toHaveValue('الأصول المتداولة');
    const kind = await select('النوع');
    expect(kind).toHaveTextContent('أصول');
    expect(kind).toBeDisabled();
    expect(await select('الطبيعة')).toHaveTextContent('مدين');
    // An asset account may be limited to a currency; it starts on "أي عملة".
    expect(await select('العملة')).toHaveTextContent('أي عملة');
    // "حفظ وإضافة آخر" is on a new account only.
    expect(screen.getAllByRole('button', { name: 'حفظ وإضافة آخر' }).length).toBeGreaterThan(0);
  });

  it('a new final account under "البنوك" in dollars goes back to S2-01 with its parents open and the account marked', async () => {
    const { sent } = api();
    const router = open('/accounts/new?parent_id=5');
    expect(await input('الحساب الأب')).toHaveValue('البنوك');
    await type('رمز الحساب', '1111');
    await type('اسم الحساب', 'بنك فلسطين');
    await type('الاسم بالإنجليزية', 'Bank of Palestine');
    await choose('العملة', 'USD — دولار أمريكي');
    save();

    await waitFor(() => expect(router.state.location.pathname).toBe('/accounts'));
    expect(sent[0]!.body).toEqual({ parent_id: 5, type: 'asset', code: '1111', name_ar: 'بنك فلسطين', name_en: 'Bank of Palestine', is_group: false, normal_balance: 'debit', currency_id: 2 });
    expect(await screen.findByText(/^أُضيف الحساب\s*\S*بنك فلسطين/)).toBeInTheDocument();
    // "الأصول", "الأصول المتداولة" and "البنوك" are open, and the new row is marked and takes the focus.
    const table = await screen.findByRole('table', { name: 'شجرة الحسابات' });
    const row = (await within(table).findByText('بنك فلسطين')).closest('tr')!;
    expect(row).toHaveAttribute('data-marked', 'true');
    await waitFor(() => expect(document.activeElement).toBe(row));
    expect(within(table).getByRole('button', { name: 'إغلاق البنوك' })).toHaveAttribute('aria-expanded', 'true');
    // The reveal is taken once: a later return to this entry (Back, a reload) opens the tree as usual.
    await waitFor(() => expect(router.state.location.state).toBeNull());
    expect(row).toHaveAttribute('data-marked', 'true');
  });

  it('a save never takes back a user who opened another screen while the parents were read', async () => {
    api();
    let release = () => {};
    const held = new Promise<void>((resolve) => (release = resolve));
    let read = 0;
    server.use(
      http.get('*/api/v1/accounts/2', async () => {
        read = 1;
        await held;
        read = 2;
        return HttpResponse.json({ message: 'غير موجود', code: 'not_found' }, { status: 404 });
      }),
    );
    const router = open('/accounts/new?parent_id=5');
    await type('رمز الحساب', '1111');
    await type('اسم الحساب', 'بنك فلسطين');
    save();
    expect(await screen.findByText(/^أُضيف الحساب\s*\S*بنك فلسطين/)).toBeInTheDocument();
    await waitFor(() => expect(read).toBe(1));

    const visited: string[] = [];
    router.subscribe((state) => void visited.push(state.location.pathname));
    fireEvent.click(screen.getAllByRole('link', { name: 'فواتير المبيعات' })[0]!);
    await heading('فواتير المبيعات');
    release();
    await waitFor(() => expect(read).toBe(2));
    // The answer reaches the page and the form's own steps after it run.
    await act(() => new Promise((resolve) => setTimeout(resolve, 100)));
    expect(visited).not.toContain('/accounts');
    expect(router.state.location.pathname).toBe('/sales-invoices');
  });

  it('an account saved under a switched-off group goes back to S2-01 on "الكل", where its parent shows', async () => {
    const { state } = api();
    state.accounts.find((a) => a.id === 5)!.is_active = false;
    const router = open('/accounts/new?parent_id=5');
    expect(await input('الحساب الأب')).toHaveValue('البنوك');
    await type('رمز الحساب', '1111');
    await type('اسم الحساب', 'بنك فلسطين');
    save();
    await waitFor(() => expect(router.state.location.pathname).toBe('/accounts'));
    expect(new URLSearchParams(router.state.location.search).get('filter[is_active]')).toBe('');
  });

  it('a group with sub-accounts keeps its type and its group flag, and is never its own parent', async () => {
    const { sent } = api();
    open('/accounts/2/edit');
    expect(await heading('11 الأصول المتداولة')).toBeInTheDocument();
    // The server refuses both changes while the group has children (account_has_children).
    expect(await select('النوع')).toBeDisabled();
    expect(screen.getByRole('switch', { name: label('حساب رئيسي') })).toBeDisabled();
    expect(screen.getByText('حساب رئيسي له فروع: لا يتغير نوعه ولا كونه رئيسياً')).toBeInTheDocument();

    await pickParent('الأصول المتداولة');
    const parent = await input('الحساب الأب');
    await waitFor(() => expect(parent).toHaveAttribute('aria-invalid', 'true'));
    expect(parent).toHaveAccessibleDescription(expect.stringContaining('لا يكون الحساب أباً لنفسه'));
    // A valid parent picked next clears the refusal at once, before any save.
    fireEvent.change(parent, { target: { value: 'الأصول' } });
    fireEvent.click(await screen.findByRole('option', { name: /^1\s+الأصول$/ }, { timeout: 3000 }));
    await waitFor(() => expect(parent).not.toHaveAttribute('aria-invalid', 'true'));

    // Picked again and saved, it is refused before any call, the focus on the parent.
    await pickParent('الأصول المتداولة');
    save();
    await waitFor(() => expect(parent).toHaveAttribute('aria-invalid', 'true'));
    await waitFor(() => expect(document.activeElement).toBe(parent));
    expect(sent).toHaveLength(0);
  });

  it('a field corrected after a refusal leaves no stale message', async () => {
    api();
    open('/accounts/new?parent_id=2');
    await heading('حساب جديد');
    await type('رمز الحساب', '1100');
    await type('اسم الحساب', 'صندوق الفرع');
    save();
    expect(await screen.findByText('لم يُحفظ الحساب: صحّح الحقول المعلَّمة ثم احفظ')).toBeInTheDocument();
    await type('رمز الحساب', '1199');
    await waitFor(() => expect(screen.queryByText('لم يُحفظ الحساب: صحّح الحقول المعلَّمة ثم احفظ')).not.toBeInTheDocument());
    expect(screen.queryByText('رمز الحساب مستخدم')).not.toBeInTheDocument();
  });

  it('"إلغاء" goes back to the S2-01 it came from, with its filters', async () => {
    api();
    const tree = '/accounts?filter%5Btype%5D=expense&filter%5Bis_active%5D=';
    const router = open('/accounts/3/edit', { tree, fromTree: true });
    await heading('1101 الصندوق الرئيسي');
    fireEvent.click(screen.getAllByRole('button', { name: 'إلغاء' })[0]!);
    await waitFor(() => expect(router.state.location.pathname).toBe('/accounts'));
    expect(`${router.state.location.pathname}${router.state.location.search}`).toBe(tree);
    expect(router.state.historyAction).toBe('POP');
  });

  it('a revenue account has no currency select, and choosing a type sets its nature', async () => {
    const { sent } = api();
    open('/accounts/new?parent_id=9');
    await heading('حساب جديد');
    expect(await select('النوع')).toHaveTextContent('إيرادات');
    expect(await select('الطبيعة')).toHaveTextContent('دائن');
    expect(screen.queryByRole('combobox', { name: label('العملة') })).not.toBeInTheDocument();
    await type('رمز الحساب', '4102');
    await type('اسم الحساب', 'إيرادات خدمات');
    save();
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0]!.body).toMatchObject({ parent_id: 9, type: 'revenue', normal_balance: 'credit', currency_id: null });
  });

  it('a system account shows its badge and key, and keeps its type, nature and group flag', async () => {
    api();
    open('/accounts/4/edit');
    expect(await heading('1102 ذمم العملاء')).toBeInTheDocument();
    const header = screen.getByRole('heading', { level: 1 }).closest('header')!;
    expect(within(header).getByText('حساب نظام')).toBeInTheDocument();
    expect(within(header).getByText('مفتاح النظام: ذمم العملاء')).toBeInTheDocument();
    expect(await select('النوع')).toBeDisabled();
    expect(await select('الطبيعة')).toBeDisabled();
    expect(screen.getByRole('switch', { name: label('حساب رئيسي') })).toBeDisabled();
    expect(screen.getByText('حساب نظام: لا يتغير نوعه ولا طبيعته ولا كونه رئيسياً')).toBeInTheDocument();
    // Its code and names still change; "حفظ وإضافة آخر" is not offered on edit.
    expect(await input('رمز الحساب')).toBeEnabled();
    expect(screen.queryByRole('button', { name: 'حفظ وإضافة آخر' })).not.toBeInTheDocument();
  });

  it('"حفظ وإضافة آخر" empties the form and keeps the parent and type', async () => {
    const { sent } = api();
    const router = open('/accounts/new?parent_id=5');
    expect(await input('الحساب الأب')).toHaveValue('البنوك');
    await type('رمز الحساب', '1111');
    await type('اسم الحساب', 'بنك القدس');
    fireEvent.click(screen.getAllByRole('button', { name: 'حفظ وإضافة آخر' })[0]!);

    expect(await screen.findByText(/^أُضيف الحساب\s*\S*بنك القدس/)).toBeInTheDocument();
    await waitFor(async () => expect(await input('رمز الحساب')).toHaveValue(''));
    expect(await input('اسم الحساب')).toHaveValue('');
    expect(await input('الحساب الأب')).toHaveValue('البنوك');
    expect(await select('النوع')).toHaveTextContent('أصول');
    expect(router.state.location.pathname).toBe('/accounts/new');
    await waitFor(async () => expect(document.activeElement).toBe(await input('رمز الحساب')));

    await type('رمز الحساب', '1112');
    await type('اسم الحساب', 'البنك العربي');
    save();
    await waitFor(() => expect(router.state.location.pathname).toBe('/accounts'));
    expect(sent.map((s) => s.body.code)).toEqual(['1111', '1112']);
    expect(sent[1]!.body).toMatchObject({ parent_id: 5, type: 'asset' });
  });

  it('Escape asks before leaving a changed form, and "إلغاء" of an unchanged one goes straight back', async () => {
    api();
    const router = open('/accounts/3/edit');
    await heading('1101 الصندوق الرئيسي');
    await type('اسم الحساب', 'الصندوق');
    fireEvent.keyDown(await input('اسم الحساب'), { key: 'Escape' });
    const dialog = await screen.findByRole('alertdialog');
    expect(within(dialog).getByText('ترك التغييرات؟')).toBeInTheDocument();
    fireEvent.click(within(dialog).getByRole('button', { name: 'إلغاء' }));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
    expect(router.state.location.pathname).toBe('/accounts/3/edit');
    expect(await input('اسم الحساب')).toHaveValue('الصندوق');

    await type('اسم الحساب', 'الصندوق الرئيسي');
    fireEvent.click(screen.getAllByRole('button', { name: 'إلغاء' })[0]!);
    await waitFor(() => expect(router.state.location.pathname).toBe('/accounts'));
  });

  it('a link of the sidebar asks before leaving a changed form (decision 93)', async () => {
    api();
    const router = open('/accounts/3/edit');
    await heading('1101 الصندوق الرئيسي');
    await type('اسم الحساب', 'الصندوق');
    fireEvent.click(screen.getAllByRole('link', { name: 'شجرة الحسابات' })[0]!);
    const dialog = await screen.findByRole('alertdialog');
    expect(within(dialog).getByText('ترك التغييرات؟')).toBeInTheDocument();
    fireEvent.click(within(dialog).getByRole('button', { name: 'إلغاء' }));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
    expect(router.state.location.pathname).toBe('/accounts/3/edit');
    expect(await input('اسم الحساب')).toHaveValue('الصندوق');
  });

  it("another company's account answers 404: the page of S1-14", async () => {
    api();
    open('/accounts/999/edit');
    expect(await screen.findByRole('heading', { name: 'الصفحة غير موجودة' })).toBeInTheDocument();
  });

  it('a viewer never opens the form', async () => {
    api({ me: 'viewer' });
    open('/accounts/new');
    expect(await screen.findByRole('heading', { name: 'لا تملك صلاحية لفتح هذه الصفحة' })).toBeInTheDocument();
  });
});

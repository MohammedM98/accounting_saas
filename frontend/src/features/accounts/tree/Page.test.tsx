import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeAll, describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { lastDays } from '@/lib/date';
import { slowQuestion } from '@/test/closing';
import { meAnswers, type MeAnswer } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S2-01 Chart of accounts (docs/screens/S2.md, PK-04-P4-01), on the API of PK-04-P3-02 to P3-04
// mocked as it answers: `GET /api/v1/accounts` one level per call with `filter[parent_id]`, a flat
// page of hits with `path` on a search, each row with `balance` and `balance_side` under
// `include=balance` as of `balance_date` (PK-05-P3-09, decision 123: the amount without sign, zero
// `0.0000` with no side); the writes answer the account, or 409 `has_history` (R-12), or 422
// `validation_failed` on `system_key`. The server half of each example is
// backend/tests/Feature/Accounting/AccountsListTest.php and AccountsTest.php.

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
  type: string;
  is_group: boolean;
  currency: { id: number; code: string } | null;
  system_key: string | null;
  is_active: boolean;
};

const acc = (id: number, parent_id: number | null, code: string, name_ar: string, type: string, is_group: boolean, system_key: string | null = null): Account => ({
  id,
  parent_id,
  code,
  name_ar,
  type,
  is_group,
  currency: null,
  system_key,
  is_active: true,
});

// A part of the seeded chart (backend/database/data/chart_of_accounts_ps.php).
const CHART: Account[] = [
  acc(1, null, '1', 'الأصول', 'asset', true),
  acc(2, 1, '11', 'الأصول المتداولة', 'asset', true),
  acc(3, 2, '1101', 'الصندوق الرئيسي', 'asset', false),
  acc(4, 2, '1102', 'ذمم العملاء', 'asset', false, 'receivables'),
  acc(5, 2, '1103', 'شيكات في الصندوق', 'asset', false, 'notes_receivable'),
  acc(6, 1, '12', 'الأصول الثابتة', 'asset', true),
  acc(7, null, '2', 'الخصوم', 'liability', true),
  acc(8, null, '3', 'حقوق الملكية', 'equity', true),
  acc(9, null, '4', 'الإيرادات', 'revenue', true),
  acc(10, null, '5', 'المصروفات', 'expense', true),
];

/** The balances the server gives: 650.0000 today, 120.5000 on 31/03/2026, on «الأصول» down to «الصندوق الرئيسي» (debit) and «الإيرادات» (credit); the rest zero. */
const balances = (date: string): Record<number, [string, 'debit' | 'credit']> => {
  const amount = date === '2026-03-31' ? '120.5000' : '650.0000';
  return { 1: [amount, 'debit'], 2: [amount, 'debit'], 3: [amount, 'debit'], 9: [amount, 'credit'] };
};

function api({ me = 'owner' as MeAnswer, history = [] as number[] } = {}) {
  const state = { accounts: CHART.map((a) => ({ ...a, currency: a.id === 3 ? { id: 1, code: 'ILS' } : a.currency })) };
  const reads: string[] = [];
  const sent: string[] = [];
  const pathOf = (a: Account): string => {
    const names: string[] = [];
    for (let p = state.accounts.find((x) => x.id === a.parent_id); p; p = state.accounts.find((x) => x.id === p!.parent_id)) names.unshift(p.name_ar);
    return names.join(' › ');
  };
  const find = (id: unknown) => state.accounts.find((a) => String(a.id) === id)!;
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json(meAnswers[me])),
    http.get('*/api/v1/accounts', ({ request }) => {
      const q = new URL(request.url).searchParams;
      reads.push(decodeURIComponent(q.toString()));
      const search = q.get('search');
      const parent = q.get('filter[parent_id]');
      let rows: (Account & { path: string | null })[] = search
        ? state.accounts.filter((a) => a.name_ar.includes(search) || a.code.startsWith(search)).map((a) => ({ ...a, path: pathOf(a) }))
        : state.accounts.filter((a) => parent === null || String(a.parent_id) === parent).map((a) => ({ ...a, path: null }));
      if (q.get('filter[is_active]')) rows = rows.filter((a) => a.is_active === (q.get('filter[is_active]') === '1'));
      const date = q.get('balance_date') ?? today();
      const balanceOf = (a: Account) => {
        const [balance, balance_side] = balances(date)[a.id] ?? ['0.0000', null];
        return q.get('include') === 'balance' ? { balance, balance_side } : {};
      };
      const withCount = rows.map((a) => ({ ...a, ...balanceOf(a), children_count: state.accounts.filter((c) => c.parent_id === a.id).length }));
      return HttpResponse.json({ data: withCount, meta: { page: Number(q.get('page')), per_page: Number(q.get('per_page')), total: rows.length, currency_code: 'ILS' } });
    }),
    http.post('*/api/v1/accounts/:id/deactivate', ({ params }) => {
      const row = find(params.id);
      sent.push(`deactivate ${row.code}`);
      if (row.system_key) return HttpResponse.json({ message: 'البيانات المدخلة غير صحيحة', code: 'validation_failed', errors: { system_key: ['لا يُعطَّل حساب النظام'] } }, { status: 422 });
      row.is_active = false;
      return HttpResponse.json({ data: row });
    }),
    http.post('*/api/v1/accounts/:id/activate', ({ params }) => {
      const row = find(params.id);
      sent.push(`activate ${row.code}`);
      row.is_active = true;
      return HttpResponse.json({ data: row });
    }),
    http.delete('*/api/v1/accounts/:id', ({ params }) => {
      const row = find(params.id);
      sent.push(`delete ${row.code}`);
      if (history.includes(row.id)) return HttpResponse.json({ message: 'لا يمكن حذف هذا السجل لأن له حركات', code: 'has_history' }, { status: 409 });
      state.accounts = state.accounts.filter((a) => a !== row);
      return HttpResponse.json({ data: { deleted: true } });
    }),
    http.get('*/api/v1/accounts/export', ({ request }) => {
      sent.push(`export ${decodeURIComponent(new URL(request.url).search)}`);
      return new HttpResponse('PK', { headers: { 'Content-Type': 'application/octet-stream', 'Content-Disposition': "attachment; filename=chart.xlsx; filename*=utf-8''%D8%B4%D8%AC%D8%B1%D8%A9.xlsx" } });
    }),
    // S2-02, opened by "إضافة حساب فرعي" (after the export, which `:id` would match).
    http.get('*/api/v1/accounts/:id', ({ params }) => HttpResponse.json({ data: { ...find(params.id), parent: null } })),
    http.get('*/api/v1/currencies', () => HttpResponse.json({ data: [], meta: { page: 1, per_page: 100, total: 0 } })),
  );
  return { state, reads, sent };
}

function open(path = '/accounts') {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

// The first wait covers the app's cold start (lazy route, /me, the shell's lists), which can pass 1 s on a busy runner.
const table = () => screen.findByRole('table', { name: 'شجرة الحسابات' }, { timeout: 5000 });
const bodyRows = (t: HTMLElement) => within(t).getAllByRole('row').filter((row) => row.closest('tbody'));
const rowOf = async (name: string) => {
  const t = await table();
  // A system account's name can be its key's Arabic name too (شيكات في الصندوق), in two cells.
  await within(t).findAllByText(name);
  return bodyRows(t).find((row) => within(row).queryAllByText(name).length > 0)!;
};
const expand = async (name: string) => fireEvent.click(within(await rowOf(name)).getByRole('button', { name: `فتح ${name}` }));
const openMenu = async (name: string) => {
  fireEvent.pointerDown(within(await rowOf(name)).getByRole('button', { name: /^إجراءات/ }), { button: 0, ctrlKey: false });
  return screen.findByRole('menu');
};
const today = () => lastDays(1, 'Asia/Hebron').to;
const cells = (row: HTMLElement) => within(row).getAllByRole('cell').map((cell) => cell.textContent);
const items = (menu: HTMLElement) => within(menu).getAllByRole('menuitem').map((item) => item.textContent);

describe('S2-01 Chart of accounts', () => {
  it('Given the seeded chart, when the screen opens, then only the top-level accounts load (filter[parent_id]=null), and opening "الأصول" loads its children with one call', async () => {
    const { reads } = api();
    open();
    const t = await table();
    await within(t).findByText('الأصول');
    expect(reads).toEqual([`page=1&per_page=100&sort=code&filter[is_active]=1&include=balance&filter[parent_id]=null`]);
    expect(bodyRows(t).map((row) => within(row).getAllByRole('cell')[0]!.textContent)).toEqual(['1', '2', '3', '4', '5']);
    // The count line under the tree, from the API's total.
    expect(screen.getByText('5 حسابات رئيسية')).toBeInTheDocument();

    await expand('الأصول');
    expect(await within(t).findByText('الأصول المتداولة')).toBeInTheDocument();
    expect(reads.slice(1)).toEqual([`page=1&per_page=100&sort=code&filter[is_active]=1&include=balance&filter[parent_id]=1`]);
    expect(bodyRows(t)).toHaveLength(7);
  });

  it('Given an account with a posted line, when the accountant deletes it, then it is refused with has_history and the row stays', async () => {
    const { sent } = api({ me: 'accountant', history: [3] });
    open();
    await expand('الأصول');
    await expand('الأصول المتداولة');
    fireEvent.click(within(await openMenu('الصندوق الرئيسي')).getByRole('menuitem', { name: 'حذف' }));
    const dialog = await screen.findByRole('alertdialog');
    fireEvent.click(within(dialog).getByRole('button', { name: 'حذف' }));
    expect(await within(dialog).findByText('لا يمكن حذف هذا السجل لأن له حركات')).toBeInTheDocument();
    expect(sent).toEqual(['delete 1101']);
    fireEvent.click(within(dialog).getByRole('button', { name: 'إلغاء' }));
    expect(await rowOf('الصندوق الرئيسي')).toBeDefined();
  });

  it('Given the account receivables, when its row menu opens, then it has no "تعطيل"', async () => {
    api();
    open();
    await expand('الأصول');
    await expand('الأصول المتداولة');
    // The system account says so beside its name, with its key's Arabic name in its column.
    const row = await rowOf('ذمم العملاء');
    expect(within(row).getByText('حساب نظام')).toBeInTheDocument();
    expect(within(row).getAllByText('ذمم العملاء')).toHaveLength(2);
    expect(items(await openMenu('ذمم العملاء'))).toEqual(['تعديل', 'دفتر الأستاذ']);
    fireEvent.keyDown(screen.getByRole('menu'), { key: 'Escape' });
    // An ordinary final account has the whole menu.
    expect(items(await openMenu('الصندوق الرئيسي'))).toEqual(['تعديل', 'دفتر الأستاذ', 'تعطيل', 'حذف']);
  });

  it('Given a viewer, when the tree opens, then there is no "حساب جديد", no row menu change and no "حذف"; the balances and export are there', async () => {
    api({ me: 'viewer' });
    open();
    // The balance with its side, as the API gives them.
    expect(cells(await rowOf('الأصول'))).toEqual(expect.arrayContaining(['650.00', 'مدين']));
    expect(screen.queryByRole('button', { name: 'حساب جديد' })).toBeNull();
    expect(screen.getByRole('button', { name: 'تصدير Excel' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'تصدير PDF' })).toBeInTheDocument();
    // The row menu holds the ledger only; a group gets no "إضافة حساب فرعي".
    expect(items(await openMenu('الأصول'))).toEqual(['دفتر الأستاذ']);
    // Nor the F2 link, which needs periods.manage.
    expect(screen.queryByRole('link', { name: /السنة المالية/ })).toBeNull();
  });

  it('Given a search for "صندوق", when it runs, then each match shows its path and the list pages on the server', async () => {
    const { reads } = api();
    open('/accounts?search=%D8%B5%D9%86%D8%AF%D9%88%D9%82');
    const row = await rowOf('الصندوق الرئيسي');
    expect(within(row).getByText('الأصول › الأصول المتداولة')).toBeInTheDocument();
    expect(within(await rowOf('شيكات في الصندوق')).getByText('الأصول › الأصول المتداولة')).toBeInTheDocument();
    expect(reads).toEqual([`page=1&per_page=25&sort=code&search=صندوق&filter[is_active]=1&include=balance`]);
    expect(screen.getByRole('navigation', { name: 'التنقّل بين الصفحات' })).toBeInTheDocument();
    // A flat list: no chevrons, no count of top-level accounts.
    expect(within(await table()).queryByRole('button', { name: /^فتح/ })).toBeNull();
    expect(screen.queryByText(/حسابات رئيسية/)).toBeNull();
  });

  it('a phone card is laid out the same in the tree and in a search: the code, name and balance with its side on its first line, the path under it', async () => {
    api();
    // Each card of the phone's list: its first line, and the text under it.
    const cardOf = async (name: string) => {
      const list = await screen.findByRole('list', { name: 'شجرة الحسابات' });
      const item = (await within(list).findAllByText(name))[0]!.closest('li')!;
      const [first, ...under] = Array.from(item.querySelector('a, button:not([aria-label]), div')!.children);
      return { first: first!.textContent, under: under.map((line) => line.textContent) };
    };
    open('/accounts?search=%D8%B5%D9%86%D8%AF%D9%88%D9%82');
    expect(await cardOf('الصندوق الرئيسي')).toEqual({ first: '1101الصندوق الرئيسي650.00مدين', under: ['الأصول › الأصول المتداولة'] });
    // A zero balance has no side: «—» (PK-05 section 1).
    expect(await cardOf('شيكات في الصندوق')).toEqual({ first: '1103شيكات في الصندوقحساب نظام0.00—', under: ['الأصول › الأصول المتداولة'] });
    cleanup();

    api();
    open();
    await expand('الأصول');
    expect(await cardOf('الأصول المتداولة')).toEqual({ first: '11الأصول المتداولة650.00مدين', under: [] });
  });

  it('switching off asks first, then sends deactivate and says so', async () => {
    const { sent } = api();
    // An empty status is "الكل": the default (نشط) applies only when the address has none.
    open('/accounts?filter[is_active]=');
    await expand('الأصول');
    fireEvent.click(within(await openMenu('الأصول الثابتة')).getByRole('menuitem', { name: 'تعطيل' }));
    const dialog = await screen.findByRole('alertdialog');
    expect(dialog).toHaveTextContent('لن يقبل الحساب حركات جديدة، وتبقى حركاته السابقة');
    fireEvent.click(within(dialog).getByRole('button', { name: 'تعطيل' }));
    expect(await screen.findByText('عُطِّل ⁨الأصول الثابتة⁩')).toBeInTheDocument();
    expect(sent).toEqual(['deactivate 12']);
    // With every status shown, the row stays with its new badge, and its menu offers "تفعيل".
    await waitFor(async () => expect(within(await rowOf('الأصول الثابتة')).getByText('معطَّل')).toBeInTheDocument());
    fireEvent.click(within(await openMenu('الأصول الثابتة')).getByRole('menuitem', { name: 'تفعيل' }));
    await waitFor(() => expect(sent).toEqual(['deactivate 12', 'activate 12']));
  });

  it('a cancelled question keeps its words while it closes and gives the focus back to its own row', async () => {
    api();
    open();
    await expand('الأصول');
    const cancel = slowQuestion();
    for (const item of ['تعطيل', 'حذف']) {
      fireEvent.click(within(await openMenu('الأصول الثابتة')).getByRole('menuitem', { name: item }));
      await cancel('الأصول الثابتة');
      await waitFor(async () => expect(await rowOf('الأصول الثابتة')).toHaveFocus());
    }
  });

  it('after a delete the row leaves and the focus goes to the first row left', async () => {
    api();
    open();
    fireEvent.click(within(await openMenu('المصروفات')).getByRole('menuitem', { name: 'حذف' }));
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'حذف' }));
    await waitFor(async () => expect(bodyRows(await table())).toHaveLength(4));
    await waitFor(async () => expect(await rowOf('الأصول')).toHaveFocus());
  });

  it('a group offers "إضافة حساب فرعي", the main action "حساب جديد", and the F2 link to the fiscal years', async () => {
    api();
    const router = open();
    expect(items(await openMenu('الأصول'))).toEqual(['إضافة حساب فرعي', 'تعديل', 'دفتر الأستاذ', 'تعطيل', 'حذف']);
    fireEvent.click(screen.getByRole('menuitem', { name: 'إضافة حساب فرعي' }));
    await waitFor(() => expect(router.state.location.pathname + router.state.location.search).toBe('/accounts/new?parent_id=1'));
    // S2-02 opens under the group (PK-04-P4-02).
    expect(await screen.findByRole('combobox', { name: /^الحساب الأب/ })).toHaveValue('الأصول');

    void router.navigate('/accounts');
    fireEvent.click(await screen.findByRole('link', { name: 'حساب جديد' }));
    await waitFor(() => expect(router.state.location.pathname).toBe('/accounts/new'));

    void router.navigate('/accounts');
    expect(await screen.findByRole('link', { name: 'الخطوة التالية: السنة المالية' })).toHaveAttribute('href', '/fiscal-years');
  });

  it('Enter on a row opens "تعديل" for accounts.manage, else the ledger', async () => {
    api({ me: 'viewer' });
    const router = open();
    fireEvent.keyDown(await rowOf('الخصوم'), { key: 'Enter' });
    await waitFor(() => expect(router.state.location.pathname + router.state.location.search).toBe('/reports/general-ledger?account_id=7'));
  });

  it('"الكل" stays in the address, so a return to the page keeps every account; an address with no status opens on "نشط"', async () => {
    const { reads } = api();
    const router = open();
    await rowOf('الأصول');
    fireEvent.keyDown(screen.getByRole('combobox', { name: 'الحالة' }), { key: 'Enter' });
    fireEvent.click(await screen.findByRole('option', { name: 'الكل' }));
    await waitFor(() => expect(reads.at(-1)).toBe(`page=1&per_page=100&sort=code&include=balance&filter[parent_id]=null`));
    expect(decodeURIComponent(router.state.location.search)).toBe('?filter[is_active]=');

    // Back from another screen: the same address, the same list.
    await router.navigate('/accounts/1/edit');
    await router.navigate(-1);
    await rowOf('الأصول');
    expect(decodeURIComponent(router.state.location.search)).toBe('?filter[is_active]=');
    expect(screen.getByRole('combobox', { name: 'الحالة' })).toHaveTextContent('الكل');

    // The sidebar's plain link: the default again.
    await router.navigate('/accounts');
    await waitFor(() => expect(decodeURIComponent(router.state.location.search)).toBe('?filter[is_active]=1'));
    // The active list is still in the cache: no new call.
    await waitFor(() => expect(screen.getByRole('combobox', { name: 'الحالة' })).toHaveTextContent('نشط'));
  });

  it('the balance and its side show as the API gives them, as of today; a zero balance shows «—» for its side', async () => {
    api();
    open();
    const t = await table();
    expect(within(t).getByRole('columnheader', { name: /^الرصيد/ })).toBeInTheDocument();
    expect(within(t).getByRole('columnheader', { name: 'جهة الرصيد' })).toBeInTheDocument();
    expect(cells(await rowOf('الأصول'))).toEqual(expect.arrayContaining(['650.00', 'مدين']));
    expect(cells(await rowOf('الإيرادات'))).toEqual(expect.arrayContaining(['650.00', 'دائن']));
    const liabilities = cells(await rowOf('الخصوم'));
    expect(liabilities).toEqual(expect.arrayContaining(['0.00']));
    expect(liabilities).not.toContain('مدين');
    expect(liabilities).not.toContain('دائن');
    expect(liabilities).toContain('—');
    // The balances date opens on today in the company's time zone.
    expect(screen.getByLabelText('تاريخ الأرصدة')).toHaveValue(today().split('-').reverse().join('/'));
  });

  it('a balances date chosen in the filter bar asks the server again with balance_date, stays in the address, and keeps the open groups open', async () => {
    const { reads } = api();
    const router = open();
    await rowOf('الأصول');
    await expand('الأصول');
    await rowOf('الأصول المتداولة');
    fireEvent.change(screen.getByLabelText('تاريخ الأرصدة'), { target: { value: '31/03/2026' } });
    await waitFor(async () => expect(cells(await rowOf('الأصول'))).toEqual(expect.arrayContaining(['120.50', 'مدين'])));
    expect(router.state.location.search).toContain('balance_date=2026-03-31');
    // A date half retyped keeps its text, and the address keeps the last whole date.
    fireEvent.change(screen.getByLabelText('تاريخ الأرصدة'), { target: { value: '3' } });
    expect(screen.getByLabelText('تاريخ الأرصدة')).toHaveValue('3');
    expect(router.state.location.search).toContain('balance_date=2026-03-31');
    // The date changes the numbers, not the rows: the open group stays open and reads its children as of the same date.
    await waitFor(async () => expect(cells(await rowOf('الأصول المتداولة'))).toEqual(expect.arrayContaining(['120.50', 'مدين'])));
    expect(reads).toEqual(
      expect.arrayContaining([
        'page=1&per_page=100&sort=code&filter[is_active]=1&include=balance&balance_date=2026-03-31&filter[parent_id]=null',
        'page=1&per_page=100&sort=code&filter[is_active]=1&include=balance&balance_date=2026-03-31&filter[parent_id]=1',
      ]),
    );
  });

  it('exports the chart with the current filters', async () => {
    const { sent } = api();
    const clicked: string[] = [];
    const click = HTMLAnchorElement.prototype.click;
    HTMLAnchorElement.prototype.click = function (this: HTMLAnchorElement) {
      clicked.push(this.download);
    };
    URL.createObjectURL ??= () => 'blob:chart';
    URL.revokeObjectURL ??= () => {};
    try {
      open('/accounts?filter[type]=asset');
      await rowOf('الأصول');
      fireEvent.click(await screen.findByRole('button', { name: 'تصدير Excel' }));
      await waitFor(() => expect(clicked).toEqual(['شجرة.xlsx']));
      expect(sent).toEqual(['export ?format=xlsx&filter[type]=asset&filter[is_active]=1']);
    } finally {
      HTMLAnchorElement.prototype.click = click;
    }
  });
});

import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeAll, beforeEach, describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { meAnswers, type MeAnswer } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S3-04 Cash boxes and bank accounts (docs/screens/S3.md, PK-06-P4-04), on the API of PK-06-P3-05
// mocked as it answers (decision 142): `GET /api/v1/cash-accounts?include=balance` with each row's
// balance in its own currency, `in_use` and the strip in `meta.stats`; the writes answer the cash
// account, or 422 `cash_ledger_invalid`, `cash_ledger_taken` and `validation_failed`, or 409
// `has_history` and `cash_box_negative`. The server half of each example is
// backend/tests/Feature/Trade/CashAccountsTest.php.

beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});
beforeEach(() => localStorage.clear());

type Ledger = { id: number; code: string; name_ar: string; currency_id: number | null; control?: boolean };
type Box = {
  id: number;
  type: 'cash' | 'bank';
  name: string;
  branch: { id: number; name: string } | null;
  account: { id: number; code: string; name_ar: string };
  currency: { id: number; code: string; decimal_places: number };
  bank_name: string | null;
  bank_branch: string | null;
  account_number: string | null;
  iban: string | null;
  is_active: boolean;
  in_use: boolean;
  balance: string;
};

const currency = (id: number, code: string, name_ar: string, is_base = false, decimal_places = 2) => ({
  id, code, name_ar, name_en: code, symbol: code, decimal_places, is_base, is_active: true, latest_rate: '1.00000000', latest_rate_date: null,
});
const CURRENCIES = [currency(1, 'ILS', 'شيكل', true), currency(2, 'USD', 'دولار'), currency(3, 'JOD', 'دينار', false, 3)];
const BRANCHES = [
  { id: 1, code: 'MAIN', name: 'الفرع الرئيسي', address: null, phone: null, is_default: true, is_active: true },
  { id: 2, code: 'RAM', name: 'فرع رام الله', address: null, phone: null, is_default: false, is_active: true },
];
const LEDGERS: Ledger[] = [
  { id: 11, code: '1101', name_ar: 'الصندوق', currency_id: 1 },
  { id: 12, code: '1102', name_ar: 'بنك فلسطين دولار', currency_id: 2 },
  { id: 13, code: '1103', name_ar: 'صندوق المعرض', currency_id: 1 },
  { id: 14, code: '1104', name_ar: 'صندوق الدولار', currency_id: 2 },
  { id: 15, code: '1201', name_ar: 'ذمم العملاء', currency_id: 1, control: true },
];
const ledger = (id: number) => {
  const { code, name_ar } = LEDGERS.find((one) => one.id === id)!;
  return { id, code, name_ar };
};
const money = (id: number) => {
  const { code, decimal_places } = CURRENCIES.find((one) => one.id === id)!;
  return { id, code, decimal_places };
};

const MAIN_BOX: Box = {
  id: 1, type: 'cash', name: 'الصندوق الرئيسي', branch: { id: 1, name: 'الفرع الرئيسي' }, account: ledger(11), currency: money(1),
  bank_name: null, bank_branch: null, account_number: null, iban: null, is_active: true, in_use: true, balance: '380.0000',
};
const BANK: Box = {
  id: 2, type: 'bank', name: 'بنك فلسطين', branch: null, account: ledger(12), currency: money(2),
  bank_name: 'بنك فلسطين', bank_branch: 'البيرة', account_number: '0451-330', iban: 'PS92PALS000000000400123456702', is_active: true, in_use: false, balance: '-25.5000',
};

const invalid = (code: string, field: string, message: string) => HttpResponse.json({ message, code, errors: { [field]: [message] } }, { status: 422 });
const INVALID = 'حساب الصندوق أو البنك يجب أن يكون حساب أصول فرعياً بعملته نفسها';
const TAKEN = 'هذا الحساب مربوط بصندوق أو بنك آخر';
const IN_USE = 'على الصندوق أو البنك حركات، فلا يتغير نوعه ولا عملته ولا حسابه في الشجرة';
const HISTORY = 'لا يمكن حذف هذا السجل لأن له حركات';
const figure = (value: string) => ({ value, previous: null, change: null });

function api(boxes: Box[], { me = 'owner' as MeAnswer, used = [] as number[] } = {}) {
  const state = { boxes: boxes.map((box) => ({ ...box })) };
  const sent: string[] = [];
  const bodies: Record<string, unknown>[] = [];
  const reads: URLSearchParams[] = [];
  const pickers: URLSearchParams[] = [];
  const find = (id: unknown) => state.boxes.find((box) => String(box.id) === id)!;
  const isUsed = (box: Box) => box.in_use || used.includes(box.id);
  const refused = (body: Record<string, unknown>, own?: Box) => {
    if (own && isUsed(own) && body.currency_id !== own.currency.id) return invalid('validation_failed', 'currency_id', IN_USE);
    if (LEDGERS.find((one) => one.id === body.account_id)?.currency_id !== body.currency_id) return invalid('cash_ledger_invalid', 'account_id', INVALID);
    if (state.boxes.some((box) => box !== own && box.account.id === body.account_id)) return invalid('cash_ledger_taken', 'account_id', TAKEN);
    return null;
  };
  const write = (box: Box, body: Record<string, unknown>) =>
    Object.assign(box, {
      ...body,
      branch: BRANCHES.find((branch) => branch.id === body.branch_id) ?? null,
      currency: money(body.currency_id as number),
      account: ledger(body.account_id as number),
    }) as Box;
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json(meAnswers[me])),
    http.get('*/api/v1/branches', () => HttpResponse.json({ data: BRANCHES, meta: { page: 1, per_page: 100, total: 2 } })),
    http.get('*/api/v1/currencies', () => HttpResponse.json({ data: CURRENCIES, meta: { page: 1, per_page: 100, total: 3 } })),
    http.get('*/api/v1/fiscal-years', () =>
      HttpResponse.json({ data: [{ id: 1, name: '2026', start_date: '2026-01-01', end_date: '2026-12-31', status: 'open' }], meta: { page: 1, per_page: 100, total: 1 } }),
    ),
    http.get('*/api/v1/cash-accounts', ({ request }) => {
      const q = new URL(request.url).searchParams;
      reads.push(q);
      let rows = state.boxes;
      const search = q.get('search');
      if (search) rows = rows.filter((box) => box.name.includes(search));
      if (q.get('filter[is_active]')) rows = rows.filter((box) => box.is_active === (q.get('filter[is_active]') === '1'));
      return HttpResponse.json({
        data: rows,
        meta: {
          page: 1, per_page: 25, total: rows.length, currency_code: 'ILS',
          stats: { cash_total: figure('1380.0000'), bank_total: figure('-94.3500'), cheques_in_hand_total: figure('2150.5000') },
        },
      });
    }),
    http.get('*/api/v1/accounts', ({ request }) => {
      const q = new URL(request.url).searchParams;
      pickers.push(q);
      const taken = state.boxes.map((box) => box.account.id);
      const rows = LEDGERS.filter(
        (one) =>
          String(one.currency_id) === q.get('filter[currency_id]') &&
          !(q.get('filter[exclude_control]') === '1' && one.control) &&
          !(q.get('filter[exclude_cash]') === '1' && taken.includes(one.id)),
      );
      return HttpResponse.json({ data: rows, meta: { page: 1, per_page: 25, total: rows.length } });
    }),
    http.post('*/api/v1/cash-accounts', async ({ request }) => {
      const body = (await request.json()) as Record<string, unknown>;
      sent.push(`create ${String(body.name)}`);
      bodies.push(body);
      const refusal = refused(body);
      if (refusal) return refusal;
      const row = write({ ...MAIN_BOX, id: 90, in_use: false, balance: '0.0000' }, body);
      state.boxes.push(row);
      return HttpResponse.json({ data: row }, { status: 201 });
    }),
    http.put('*/api/v1/cash-accounts/:id', async ({ params, request }) => {
      const box = find(params.id);
      const body = (await request.json()) as Record<string, unknown>;
      sent.push(`update ${box.id}`);
      bodies.push(body);
      return refused(body, box) ?? HttpResponse.json({ data: write(box, body) });
    }),
    http.post('*/api/v1/cash-accounts/:id/:action', ({ params }) => {
      const box = find(params.id);
      sent.push(`${String(params.action)} ${box.id}`);
      box.is_active = params.action === 'activate';
      return HttpResponse.json({ data: box });
    }),
    http.delete('*/api/v1/cash-accounts/:id', ({ params }) => {
      const box = find(params.id);
      sent.push(`delete ${box.id}`);
      if (isUsed(box)) return HttpResponse.json({ message: HISTORY, code: 'has_history' }, { status: 409 });
      state.boxes = state.boxes.filter((one) => one !== box);
      return HttpResponse.json({ data: { deleted: true } });
    }),
  );
  return { state, sent, bodies, reads, pickers };
}

function open(path = '/cash-accounts') {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

const table = () => screen.findByRole('table', { name: 'الصناديق والحسابات البنكية' });
const bodyRows = (t: HTMLElement) => within(t).getAllByRole('row').filter((row) => row.closest('tbody'));
const rowOf = async (name: string) => (await waitFor(async () => {
  const row = bodyRows(await table()).find((one) => one.textContent?.includes(name));
  expect(row).toBeDefined();
  return row!;
}))!;
const openMenu = (row: HTMLElement) => {
  fireEvent.pointerDown(within(row).getByRole('button', { name: /^إجراءات/ }), { button: 0, ctrlKey: false });
  return screen.findByRole('menu');
};
const choose = async (name: string, item: string) => fireEvent.click(within(await openMenu(await rowOf(name))).getByRole('menuitem', { name: item }));
const select = async (dialog: HTMLElement, label: RegExp, option: RegExp | string) => {
  fireEvent.click(within(dialog).getByRole('combobox', { name: label }));
  fireEvent.click(await screen.findByRole('option', { name: option }));
  // The list gives the focus back to its box before anything else is opened, as it does for a person.
  await waitFor(() => expect(within(dialog).getByRole('combobox', { name: label })).toHaveFocus());
};
const picker = (dialog: HTMLElement) => within(dialog).getByRole('combobox', { name: /الحساب في الشجرة/ });
const pick = async (dialog: HTMLElement, name: RegExp) => {
  await waitFor(() => expect(picker(dialog)).toBeEnabled());
  fireEvent.click(picker(dialog));
  fireEvent.click(await screen.findByRole('option', { name }));
};
const fill = (dialog: HTMLElement, label: RegExp, value: string) => fireEvent.change(within(dialog).getByLabelText(label), { target: { value } });
const newDialog = async () => {
  fireEvent.click((await screen.findAllByRole('button', { name: 'صندوق أو حساب بنكي جديد' }))[0]!);
  const dialog = await screen.findByRole('dialog', { name: 'صندوق أو حساب بنكي جديد' });
  await waitFor(() => expect(within(dialog).getByRole('combobox', { name: /العملة/ })).toHaveTextContent('ILS'));
  return dialog;
};
const save = (dialog: HTMLElement) => fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));

describe('S3-04 Cash boxes and bank accounts', () => {
  it('Given an ILS cash box, when a ledger account limited to USD is picked by a direct POST, then it is refused with cash_ledger_invalid', async () => {
    // The picker lists ILS ledgers only; the server's refusal still shows beside it.
    api([]);
    open();
    const dialog = await newDialog();
    fill(dialog, /^الاسم/, 'صندوق المعرض');
    await pick(dialog, /صندوق المعرض/);
    server.use(http.post('*/api/v1/cash-accounts', () => invalid('cash_ledger_invalid', 'account_id', INVALID)));
    save(dialog);
    await waitFor(() => expect(picker(dialog)).toHaveAccessibleDescription(new RegExp(INVALID)));
  });

  it('Given an account already tied to "الصندوق الرئيسي", when a second cash box is saved on it, then it is refused with cash_ledger_taken', async () => {
    const { state, sent } = api([]);
    open();
    const dialog = await newDialog();
    fill(dialog, /^الاسم/, 'صندوق ثانٍ');
    await pick(dialog, /1101/);
    // Another user ties the account after the picker listed it.
    state.boxes.push({ ...MAIN_BOX });
    save(dialog);
    await waitFor(() => expect(picker(dialog)).toHaveAccessibleDescription(new RegExp(TAKEN)));
    expect(sent).toEqual(['create صندوق ثانٍ']);
  });

  it('Given a bank with a posted manual entry, when its currency is changed, then it is refused with validation_failed; when it is deleted, then it is refused with has_history', async () => {
    // The list was read before the entry was posted, so the currency is open and "حذف" is still offered.
    // A voucher in place of the manual entry: PK-08.
    const { sent } = api([BANK], { used: [2] });
    open();
    await choose('بنك فلسطين', 'تعديل');
    const dialog = await screen.findByRole('dialog', { name: 'تعديل صندوق أو حساب بنكي' });
    await waitFor(() => expect(within(dialog).getByRole('combobox', { name: /العملة/ })).toHaveTextContent('USD'));
    await select(dialog, /العملة/, /ILS/);
    await pick(dialog, /1103/);
    save(dialog);
    expect(await within(dialog).findByText(IN_USE)).toBeInTheDocument();
    fireEvent.click(within(dialog).getByRole('button', { name: 'إلغاء' }));
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'ترك التغييرات' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

    await choose('بنك فلسطين', 'حذف');
    const ask = await screen.findByRole('alertdialog');
    fireEvent.click(within(ask).getByRole('button', { name: 'حذف' }));
    expect(await within(ask).findByText(HISTORY)).toBeInTheDocument();
    expect(sent).toEqual(['update 2', 'delete 2']);
  });

  it('Given a cash box with posted entries of 500.00 in and 120.00 out, when the list opens, then its balance reads 380.00 from the API', async () => {
    const { reads } = api([MAIN_BOX, BANK]);
    open();
    const row = await rowOf('الصندوق الرئيسي');
    expect(row).toHaveTextContent('ILS 380.00');
    // Each balance in its own currency, a bank's below zero with its sign.
    expect(await rowOf('بنك فلسطين')).toHaveTextContent('USD -25.50');
    // The codes sit under what they name, so the balance and the row menu fit the page at 1280.
    const row2 = await rowOf('بنك فلسطين');
    for (const code of ['1102', '0451-330']) expect(within(row2).getByText(code)).toHaveAttribute('dir', 'ltr');
    expect(within(await table()).getAllByRole('columnheader').map((header) => header.textContent)).toEqual([
      'الاسم', 'النوع', 'العملة', 'الفرع', 'الحساب في الشجرة', 'البنك ورقم الحساب', 'الرصيد (بعملته)', 'الحالة', 'إجراءات',
    ]);
    const last = reads.at(-1)!;
    expect(last.get('include')).toBe('balance');
    // Cash boxes first, then by name (part 6), opening on "نشط".
    expect(last.get('sort')).toBe('type');
    expect(last.get('filter[is_active]')).toBe('1');
  });

  it('Given a data-entry user, when they open /cash-accounts, then the 403 page shows (refused)', async () => {
    const { reads } = api([MAIN_BOX], { me: 'data_entry' });
    open();
    expect(await screen.findByRole('heading', { name: /لا تملك صلاحية/ })).toBeInTheDocument();
    expect(reads).toEqual([]);
  });

  it.todo('PK-08: Given a data-entry user, when S3-13 opens, then its cash-box picker still lists the boxes');
  it.todo('PK-08: choosing "شيكات في الصندوق" opens S3-16 filtered to in hand');

  it('the bank fields show for a bank only', async () => {
    const { bodies } = api([]);
    open();
    const dialog = await newDialog();
    const labels = [/^اسم البنك/, /^الفرع البنكي/, /^رقم الحساب/, /^IBAN/];
    for (const label of labels) expect(within(dialog).queryByLabelText(label)).toBeNull();
    await select(dialog, /النوع/, 'حساب بنكي');
    for (const label of labels) expect(within(dialog).getByLabelText(label)).toBeInTheDocument();
    expect(within(dialog).getByLabelText(/^IBAN/)).toHaveAttribute('dir', 'ltr');
    expect(within(dialog).getByLabelText(/^رقم الحساب/)).toHaveAttribute('dir', 'ltr');
    fill(dialog, /^الاسم/, 'صندوق المعرض');
    // A refused IBAN left behind neither blocks a cash box nor is sent with it.
    fill(dialog, /^IBAN/, 'PS-92');
    await select(dialog, /النوع/, 'صندوق');
    for (const label of labels) expect(within(dialog).queryByLabelText(label)).toBeNull();
    await pick(dialog, /1103/);
    save(dialog);
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(bodies).toEqual([
      { type: 'cash', name: 'صندوق المعرض', branch_id: null, currency_id: 1, account_id: 13, bank_name: null, bank_branch: null, account_number: null, iban: null },
    ]);
  });

  it('the ledger picker sends the chosen currency and leaves out control and cash ledgers', async () => {
    const { pickers } = api([MAIN_BOX]);
    open();
    const dialog = await newDialog();
    await pick(dialog, /1103/);
    const first = pickers.at(-1)!;
    expect(Object.fromEntries([...first].filter(([name]) => name.startsWith('filter')))).toEqual({
      'filter[type]': 'asset', 'filter[postable]': '1', 'filter[currency_id]': '1',
      'filter[exclude_reserved]': '1', 'filter[exclude_control]': '1', 'filter[exclude_cash]': '1',
    });
    expect(within(dialog).getByDisplayValue('صندوق المعرض')).toBeInTheDocument();
    // Another currency: the picked ledger is no longer one of its accounts, so it is dropped.
    await select(dialog, /العملة/, /USD/);
    expect(picker(dialog)).toHaveValue('');
    fireEvent.click(picker(dialog));
    const options = await screen.findAllByRole('option');
    expect(options.map((option) => option.textContent)).toEqual(['1102 بنك فلسطين دولار', '1104 صندوق الدولار']);
    expect(pickers.at(-1)!.get('filter[currency_id]')).toBe('2');
  });

  it("another currency and back gives an unused one its own ledger again, which the picker's list leaves out", async () => {
    const { bodies } = api([BANK]);
    open();
    await choose('بنك فلسطين', 'تعديل');
    const dialog = await screen.findByRole('dialog', { name: 'تعديل صندوق أو حساب بنكي' });
    await select(dialog, /العملة/, /ILS/);
    expect(picker(dialog)).toHaveValue('');
    await select(dialog, /العملة/, /USD/);
    expect(picker(dialog)).toHaveValue('بنك فلسطين دولار');
    save(dialog);
    await waitFor(() => expect(bodies).toHaveLength(1));
    expect(bodies[0]).toMatchObject({ currency_id: 2, account_id: 12 });
  });

  it('adds a bank with its fields, the IBAN without the spaces it was pasted with', async () => {
    const { bodies } = api([MAIN_BOX]);
    open();
    const dialog = await newDialog();
    await select(dialog, /النوع/, 'حساب بنكي');
    fill(dialog, /^الاسم/, 'بنك القدس');
    await select(dialog, /^الفرع(?! البنكي)/, 'فرع رام الله');
    await pick(dialog, /1103/);
    fill(dialog, /^اسم البنك/, 'بنك القدس');
    fill(dialog, /^رقم الحساب/, '٠٤٥-١');
    fill(dialog, /^IBAN/, 'PS92 PALS 0000 0000 0400 1234 5670 2\u200f');
    save(dialog);
    expect(await screen.findByText('أُضيف «بنك القدس»')).toBeInTheDocument();
    expect(await rowOf('بنك القدس')).toHaveTextContent('فرع رام الله');
    expect(bodies[0]).toEqual({
      type: 'bank', name: 'بنك القدس', branch_id: 2, currency_id: 1, account_id: 13,
      bank_name: 'بنك القدس', bank_branch: null, account_number: '045-1', iban: 'PS92PALS000000000400123456702',
    });
  });

  it('an IBAN with another sign is refused beside its field before anything is sent', async () => {
    const { sent } = api([]);
    open();
    const dialog = await newDialog();
    await select(dialog, /النوع/, 'حساب بنكي');
    fill(dialog, /^الاسم/, 'بنك القدس');
    await pick(dialog, /1103/);
    fill(dialog, /^IBAN/, 'PS92-PALS');
    save(dialog);
    await waitFor(() => expect(within(dialog).getByLabelText(/^IBAN/)).toHaveAccessibleDescription(/أحرف إنجليزية وأرقام فقط/));
    expect(sent).toEqual([]);
  });

  it('a used cash account keeps its type, currency and ledger, says why, and still changes its name', async () => {
    const { bodies } = api([MAIN_BOX]);
    open();
    await choose('الصندوق الرئيسي', 'تعديل');
    const dialog = await screen.findByRole('dialog', { name: 'تعديل صندوق أو حساب بنكي' });
    expect(within(dialog).getByRole('combobox', { name: /النوع/ })).toBeDisabled();
    expect(within(dialog).getByRole('combobox', { name: /العملة/ })).toBeDisabled();
    expect(picker(dialog)).toBeDisabled();
    // Its own ledger shows although the picker's filter leaves it out.
    expect(picker(dialog)).toHaveValue('الصندوق');
    expect(within(dialog).getByText(/عليه حركات/)).toBeInTheDocument();
    fill(dialog, /^الاسم/, 'صندوق المكتب');
    save(dialog);
    expect(await screen.findByText('حُفظ «صندوق المكتب»')).toBeInTheDocument();
    expect(bodies[0]).toMatchObject({ type: 'cash', name: 'صندوق المكتب', branch_id: 1, currency_id: 1, account_id: 11 });
  });

  it('the link under the ledger picker opens S2-02 in a new tab', async () => {
    api([]);
    open();
    const dialog = await newDialog();
    const link = within(dialog).getByRole('link', { name: /إنشاء حساب في الشجرة/ });
    expect(link).toHaveAttribute('href', '/accounts/new');
    expect(link).toHaveAttribute('target', '_blank');
  });

  it('the strip shows the three figures of the API in the base currency, and its switch hides it', async () => {
    api([MAIN_BOX, BANK]);
    open();
    const strip = await screen.findByRole('group', { name: 'إحصاءات القائمة' });
    expect(strip).toHaveTextContent('رصيد الصناديق1,380.00ILSحتى اليوم');
    expect(strip).toHaveTextContent('رصيد البنوك-94.35ILSحتى اليوم');
    expect(strip).toHaveTextContent('شيكات في الصندوق2,150.50ILSحتى اليوم');
    // S3-16 comes with PK-08: until then the figure is no button.
    expect(within(strip).queryByRole('button')).toBeNull();
    fireEvent.click(screen.getByRole('switch', { name: 'عرض الإحصاءات' }));
    await waitFor(() => expect(screen.queryByRole('group', { name: 'إحصاءات القائمة' })).toBeNull());
  });

  it('a used one has no delete; its ledger opens S2-09 for its account and the shell\'s year', async () => {
    api([MAIN_BOX, BANK]);
    const router = open();
    const menu = await openMenu(await rowOf('الصندوق الرئيسي'));
    for (const item of ['تعديل', 'دفتر الأستاذ', 'تعطيل']) expect(within(menu).getByRole('menuitem', { name: item })).toBeInTheDocument();
    expect(within(menu).queryByRole('menuitem', { name: 'حذف' })).toBeNull();
    fireEvent.click(within(menu).getByRole('menuitem', { name: 'دفتر الأستاذ' }));
    await waitFor(() => expect(router.state.location.pathname).toBe('/reports/general-ledger'));
    expect(Object.fromEntries(new URLSearchParams(router.state.location.search))).toEqual({ account_id: '11', date_from: '2026-01-01', date_to: '2026-12-31' });
  });

  it('switching one off asks first; switching it on again does not', async () => {
    const { sent } = api([MAIN_BOX, BANK]);
    open('/cash-accounts?filter%5Bis_active%5D=');
    await choose('بنك فلسطين', 'تعطيل');
    const ask = await screen.findByRole('alertdialog');
    expect(ask).toHaveTextContent('لن يظهر في السندات الجديدة، ويبقى رصيده وحركاته');
    expect(sent).toEqual([]);
    fireEvent.click(within(ask).getByRole('button', { name: 'تعطيل' }));
    await waitFor(async () => expect(within(await rowOf('بنك فلسطين')).getByText('معطَّل')).toBeInTheDocument());
    await choose('بنك فلسطين', 'تفعيل');
    await waitFor(async () => expect(within(await rowOf('بنك فلسطين')).getByText('نشط')).toBeInTheDocument());
    expect(sent).toEqual(['deactivate 2', 'activate 2']);
  });

  it('a switch-on that fails offline says so in a toast', async () => {
    api([{ ...BANK, is_active: false }]);
    open('/cash-accounts?filter%5Bis_active%5D=');
    await rowOf('بنك فلسطين');
    server.use(http.post('*/api/v1/cash-accounts/:id/:action', () => HttpResponse.error()));
    await choose('بنك فلسطين', 'تفعيل');
    expect(await screen.findByText('لم يتم، حاول مرة أخرى')).toBeInTheDocument();
  });

  it('a question that is cancelled gives the focus back to its own row', async () => {
    api([MAIN_BOX, BANK]);
    open();
    for (const item of ['تعطيل', 'حذف']) {
      await choose('بنك فلسطين', item);
      fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'إلغاء' }));
      await waitFor(async () => expect(await rowOf('بنك فلسطين')).toHaveFocus());
    }
  });

  it('after a delete the row leaves and the focus goes to the first row left', async () => {
    const { sent } = api([MAIN_BOX, BANK]);
    open();
    await choose('بنك فلسطين', 'حذف');
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'حذف' }));
    expect(await screen.findByText('حُذف «بنك فلسطين»')).toBeInTheDocument();
    await waitFor(async () => expect(await rowOf('الصندوق الرئيسي')).toHaveFocus());
    expect(bodyRows(await table())).toHaveLength(1);
    expect(sent).toEqual(['delete 2']);
  });

  it("opens on the shell's branch and follows the top bar's switch; a new one proposes it", async () => {
    const { reads } = api([MAIN_BOX]);
    const router = open();
    await rowOf('الصندوق الرئيسي');
    expect(decodeURIComponent(router.state.location.search)).toBe('?filter[is_active]=1&filter[branch_id]=');
    fireEvent.click(screen.getAllByRole('combobox', { name: 'الفرع' }).find((box) => box.textContent === 'كل الفروع')!);
    fireEvent.click(await screen.findByRole('option', { name: 'فرع رام الله' }));
    await waitFor(() => expect(reads.at(-1)!.get('filter[branch_id]')).toBe('2'));
    const dialog = await newDialog();
    expect(within(dialog).getByRole('combobox', { name: /^الفرع/ })).toHaveTextContent('فرع رام الله');
  });

  it('with none, the empty state offers a new one; with a search, "مسح التصفية"', async () => {
    api([]);
    open();
    expect(await screen.findByText('لا صناديق ولا حسابات بنكية بعد. أضف صندوقاً لتسجّل سندات القبض والصرف')).toBeInTheDocument();
    expect(screen.getAllByRole('button', { name: 'صندوق أو حساب بنكي جديد' })).toHaveLength(2);
    fireEvent.change(screen.getByRole('searchbox'), { target: { value: 'XYZ' } });
    expect(await screen.findByText('لا نتائج بهذا البحث')).toBeInTheDocument();
    expect(screen.getAllByRole('button', { name: 'مسح التصفية' })).toHaveLength(2);
  });

  it("the shell's own branch is no search: a new owner's empty list still offers the first one, and clearing a search goes back to that branch", async () => {
    api([]);
    const me = meAnswers.owner.data;
    server.use(http.get('*/api/v1/me', () => HttpResponse.json({ data: { ...me, user: { ...me.user, branch_id: 1, branch: { id: 1, name: 'الفرع الرئيسي' } } } })));
    const router = open();
    expect(await screen.findByText('لا صناديق ولا حسابات بنكية بعد. أضف صندوقاً لتسجّل سندات القبض والصرف')).toBeInTheDocument();
    expect(decodeURIComponent(router.state.location.search)).toBe('?filter[is_active]=1&filter[branch_id]=1');
    fireEvent.change(screen.getByRole('searchbox'), { target: { value: 'XYZ' } });
    const text = await screen.findByText('لا نتائج بهذا البحث');
    fireEvent.click(within(text.parentElement!).getByRole('button', { name: 'مسح التصفية' }));
    await waitFor(() => expect(decodeURIComponent(router.state.location.search)).toBe('?filter[is_active]=1&filter[branch_id]=1'));
  });

  it('Enter on a focused row opens its edit', async () => {
    api([MAIN_BOX]);
    open();
    const row = await rowOf('الصندوق الرئيسي');
    row.focus();
    fireEvent.keyDown(row, { key: 'Enter' });
    expect(await screen.findByRole('dialog', { name: 'تعديل صندوق أو حساب بنكي' })).toBeInTheDocument();
  });

  it('a read-only company sees the list without buttons or row menus', async () => {
    api([MAIN_BOX], { me: 'read_only' });
    open();
    const row = await rowOf('الصندوق الرئيسي');
    expect(within(row).queryByRole('button', { name: /^إجراءات/ })).toBeNull();
    expect(screen.queryByRole('button', { name: 'صندوق أو حساب بنكي جديد' })).toBeNull();
  });
});

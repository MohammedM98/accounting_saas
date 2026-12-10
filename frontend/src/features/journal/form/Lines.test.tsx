import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeAll, describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { meAnswers } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S2-06 Journal entry form, part 2 (docs/screens/S2.md, PK-05-P4-03): the cost center, currency and rate
// columns, the base columns and the totals from `POST …/preview`, the rounding line, `=` and the debit that
// empties the credit, and the amount fields held to the line currency's places (decision 95). The preview is
// mocked: what the screen shows is what it answered, even when its sums are wrong.

beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});

const ILS = { id: 1, code: 'ILS', name_ar: 'شيكل', decimal_places: 2, is_base: true };
const USD = { id: 2, code: 'USD', name_ar: 'دولار', decimal_places: 2, is_base: false };
const JOD = { id: 3, code: 'JOD', name_ar: 'دينار', decimal_places: 3, is_base: false };
const account = (id: number, code: string, name_ar: string, currency: { id: number; code: string } | null) => ({ id, code, name_ar, currency, is_group: false, is_active: true, is_control: false, type: 'asset' });
const ACCOUNTS = [account(11, '1101', 'الصندوق الرئيسي', null), account(41, '4101', 'المبيعات', null), account(12, '1102', 'صندوق الدولار', { id: 2, code: 'USD' }), account(13, '1103', 'صندوق الدينار', { id: 3, code: 'JOD' })];

type Preview = {
  lines: { line_no: number; base_debit: string; base_credit: string }[];
  total_debit: string;
  total_credit: string;
  difference: string;
  rounding_line: { base_debit: string; base_credit: string } | null;
  balanced: boolean;
  period: { id: number; name: string } | null;
};
const preview = (extra: Partial<Preview> = {}): Preview => ({ lines: [], total_debit: '0.0000', total_credit: '0.0000', difference: '0.0000', rounding_line: null, balanced: true, period: null, ...extra });

const savedLine = (no: number, acc: (typeof ACCOUNTS)[number], currency: typeof ILS, rate: string, debit: string | null, credit: string | null) => ({
  line_no: no,
  account: { id: acc.id, code: acc.code, name_ar: acc.name_ar, is_control: false },
  cost_center: null,
  description: null,
  currency: { id: currency.id, code: currency.code, decimal_places: currency.decimal_places },
  exchange_rate: rate,
  debit,
  credit,
  base_debit: '0.0000',
  base_credit: '0.0000',
});

/** A draft: USD debit 100.00 at 3.70 to the dollar box, ILS credit 370.00 to sales. */
const usdDraft = {
  id: 5,
  number: null,
  entry_date: '2026-03-15',
  type: 'manual',
  status: 'draft',
  description: 'بيع بالدولار',
  reference: null,
  branch: null,
  can: { update: true, post: true, reverse: false, delete: true },
  lines: [savedLine(1, ACCOUNTS[2]!, USD, '3.70000000', '100.0000', null), savedLine(2, ACCOUNTS[1]!, ILS, '1.00000000', null, '370.0000')],
};

let rateDelay = 0;

function api(answer: Preview) {
  rateDelay = 0;
  const previews: { lines: { currency_id: number | null; exchange_rate: string | null; debit: string | null; credit: string | null }[] }[] = [];
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json(meAnswers.owner)),
    http.get('*/api/v1/branches', () => HttpResponse.json({ data: [], meta: { page: 1, per_page: 100, total: 0 } })),
    http.get('*/api/v1/currencies', () => HttpResponse.json({ data: [ILS, USD, JOD], meta: { page: 1, per_page: 100, total: 3 } })),
    // USD is 3.65 in March and 3.70 from June; a late answer for the review cases of the race.
    http.get('*/api/v1/exchange-rates/latest', async ({ request }) => {
      const query = new URL(request.url).searchParams;
      const id = Number(query.get('currency_id'));
      if (rateDelay) await new Promise((resolve) => setTimeout(resolve, rateDelay));
      const rate = id === 2 ? (query.get('date')! < '2026-06-01' ? '3.65000000' : '3.70000000') : '5.20000000';
      return HttpResponse.json({ data: { currency_id: id, rate, rate_date: '2026-03-01' } });
    }),
    http.get('*/api/v1/cost-centers', () => HttpResponse.json({ data: [], meta: { page: 1, per_page: 100, total: 0 } })),
    http.get('*/api/v1/accounts', ({ request }) => {
      const search = new URL(request.url).searchParams.get('search') ?? '';
      const rows = ACCOUNTS.filter((a) => !search || a.code.includes(search) || a.name_ar.includes(search));
      return HttpResponse.json({ data: rows, meta: { page: 1, per_page: 25, total: rows.length } });
    }),
    http.get('*/api/v1/journal-entries/5', () => HttpResponse.json({ data: usdDraft })),
    http.post('*/api/v1/journal-entries/preview', async ({ request }) => {
      previews.push((await request.json()) as (typeof previews)[number]);
      return HttpResponse.json({ data: answer });
    }),
  );
  return { previews };
}

function open(path: string) {
  render(
    <Providers>
      <RouterProvider router={createMemoryRouter(createRoutes(), { initialEntries: [path] })} />
    </Providers>,
  );
}

const cell = (header: string, n: number) => screen.findByRole(header === 'الحساب' ? 'combobox' : 'textbox', { name: `${header}، السطر ${n}` });
/** The table row of line n (row 0 is the header). */
const row = async (n: number) => {
  await cell('الحساب', n);
  return screen.getAllByRole('row')[n]!;
};
const date = () => screen.findByLabelText(/^التاريخ/, { selector: 'input' });
const totals = () => screen.findByRole('group', { name: 'مجاميع القيد' });

async function pick(n: number, name: string) {
  const box = await cell('الحساب', n);
  fireEvent.change(box, { target: { value: name } });
  fireEvent.click(await screen.findByRole('option', { name: new RegExp(name) }, { timeout: 3000 }));
}
async function type(header: 'مدين' | 'دائن', n: number, value: string) {
  const box = await cell(header, n);
  fireEvent.change(box, { target: { value } });
  return box;
}

describe('S2-06 Journal entry form, part 2', () => {
  it('the USD line shows base 370.00 from the preview', async () => {
    const { previews } = api(
      preview({
        lines: [
          { line_no: 1, base_debit: '370.0000', base_credit: '0.0000' },
          { line_no: 2, base_debit: '0.0000', base_credit: '370.0000' },
        ],
        total_debit: '370.0000',
        total_credit: '370.0000',
      }),
    );
    open('/journal-entries/5/edit');
    // The rate column shows for the USD line, with the saved rate; the ILS line has none.
    expect(await cell('سعر الصرف', 1)).toHaveValue('3.70000000');
    expect(screen.queryByRole('textbox', { name: 'سعر الصرف، السطر 2' })).not.toBeInTheDocument();
    await waitFor(async () => expect(within(await row(1)).getByText('370.00')).toBeInTheDocument());
    const panel = await totals();
    expect(within(panel).getByText('الفرق')).toBeInTheDocument();
    expect(within(panel).getAllByText('370.00')).toHaveLength(2);
    expect(within(panel).getByText('0.00')).toBeInTheDocument();
    // The preview read the lines as they are: currency, rate and sides.
    expect(previews[0]!.lines[0]).toEqual({ currency_id: 2, exchange_rate: '3.70000000', debit: '100.0000', credit: null });
  });

  it('the rounding line shows when the server sends one', async () => {
    api(preview({ total_debit: '370.0100', total_credit: '370.0000', difference: '0.0100', rounding_line: { base_debit: '0.0000', base_credit: '0.0100' }, balanced: true }));
    open('/journal-entries/5/edit');
    const panel = await totals();
    await waitFor(() => expect(within(panel).getByText('سطر فرق التقريب: دائن')).toBeInTheDocument());
    expect(within(panel).getAllByText('0.01')).toHaveLength(2);
  });

  it('= fills the difference of the last preview', async () => {
    api(preview({ lines: [{ line_no: 1, base_debit: '100.0000', base_credit: '0.0000' }], total_debit: '100.0000', difference: '100.0000', balanced: false }));
    open('/journal-entries/new');
    await pick(1, 'الصندوق الرئيسي');
    await type('مدين', 1, '100');
    await pick(2, 'المبيعات');
    // The preview of the lines as typed: the base cells show only that one.
    await waitFor(async () => expect(within(await row(1)).getByText('100.00')).toBeInTheDocument());
    const credit = await cell('دائن', 2);
    fireEvent.keyDown(credit, { key: '=' });
    expect(credit).toHaveValue('100.00');
    // The debit side of a line does not take a difference that is the credit's.
    const debit = await cell('مدين', 2);
    fireEvent.change(credit, { target: { value: '' } });
    fireEvent.keyDown(debit, { key: '=' });
    expect(debit).toHaveValue('');
  });

  it('typing a debit empties the credit', async () => {
    api(preview());
    open('/journal-entries/new');
    await pick(1, 'المبيعات');
    const credit = await type('دائن', 1, '90');
    expect(credit).toHaveValue('90.00');
    await type('مدين', 1, '50');
    expect(credit).toHaveValue('');
    const debit = await type('دائن', 1, '20');
    expect(await cell('مدين', 1)).toHaveValue('');
    expect(debit).toHaveValue('20.00');
  });

  it('= does nothing while the preview has a rounding line', async () => {
    api(preview({ total_debit: '370.0300', total_credit: '370.0000', difference: '0.0300', rounding_line: { base_debit: '0.0000', base_credit: '0.0300' }, balanced: true }));
    open('/journal-entries/5/edit');
    await waitFor(async () => expect(within(await totals()).getByText('سطر فرق التقريب: دائن')).toBeInTheDocument());
    const credit = await cell('دائن', 1);
    fireEvent.keyDown(credit, { key: '=' });
    expect(credit).toHaveValue('');
  });

  it('a USD amount takes no third decimal and a JOD amount does', async () => {
    api(preview());
    open('/journal-entries/new');
    await pick(1, 'صندوق الدولار');
    await pick(2, 'صندوق الدينار');
    // Each line takes its account's currency and the latest rate of the entry's date.
    await waitFor(async () => expect(await cell('سعر الصرف', 1)).toHaveValue('3.70000000'));
    expect(await cell('سعر الصرف', 2)).toHaveValue('5.20000000');
    const usd = await type('مدين', 1, '10.12');
    fireEvent.change(usd, { target: { value: '10.125' } });
    expect(usd).toHaveValue('10.12');
    const jod = await type('دائن', 2, '10.125');
    expect(jod).toHaveValue('10.125');
    fireEvent.change(jod, { target: { value: '10.1255' } });
    expect(jod).toHaveValue('10.125');
  });

  it('a saved side of 0.0000 is empty and takes =', async () => {
    // The API answers the empty side of a saved line as 0.0000 (the column's default).
    api(preview({ total_debit: '370.0000', difference: '370.0000', balanced: false }));
    server.use(
      http.get('*/api/v1/journal-entries/5', () =>
        HttpResponse.json({ data: { ...usdDraft, lines: [usdDraft.lines[0], { ...usdDraft.lines[1]!, debit: '0.0000', credit: '0.0000' }] } }),
      ),
    );
    open('/journal-entries/5/edit');
    expect(await cell('مدين', 2)).toHaveValue('');
    expect(await cell('دائن', 1)).toHaveValue('');
    await waitFor(async () => expect(within(await totals()).getAllByText('370.00')).toHaveLength(2));
    const credit = await cell('دائن', 2);
    fireEvent.keyDown(credit, { key: '=' });
    expect(credit).toHaveValue('370.00');
  });

  it('no total is calculated in the browser', async () => {
    // Wrong on purpose: 100 + 0 is not 999, and 370 at 3.70 is not 555.
    api(
      preview({
        lines: [
          { line_no: 1, base_debit: '555.0000', base_credit: '0.0000' },
          { line_no: 2, base_debit: '0.0000', base_credit: '1.0000' },
        ],
        total_debit: '999.0000',
        total_credit: '1.0000',
        difference: '998.0000',
        balanced: false,
      }),
    );
    open('/journal-entries/5/edit');
    const panel = await totals();
    await waitFor(() => expect(within(panel).getByText('999.00')).toBeInTheDocument());
    expect(within(panel).getByText('1.00')).toBeInTheDocument();
    expect(within(panel).getByText('998.00')).toBeInTheDocument();
    expect(within(panel).getByText('غير متوازن')).toBeInTheDocument();
    expect(within(await row(1)).getByText('555.00')).toBeInTheDocument();
    expect(within(await row(2)).getByText('1.00')).toBeInTheDocument();
  });

  it('a new date takes the new latest rate on a filled line and keeps a typed one', async () => {
    api(preview());
    open('/journal-entries/new');
    await pick(1, 'صندوق الدولار');
    await pick(2, 'صندوق الدولار');
    await waitFor(async () => expect(await cell('سعر الصرف', 2)).toHaveValue('3.70000000'));
    fireEvent.change(await cell('سعر الصرف', 2), { target: { value: '4.00' } });
    fireEvent.change(await date(), { target: { value: '15/03/2026' } });
    await waitFor(async () => expect(await cell('سعر الصرف', 1)).toHaveValue('3.65000000'));
    expect(await cell('سعر الصرف', 2)).toHaveValue('4.00');
  });

  it('a rate typed before the latest one answers is kept', async () => {
    api(preview());
    rateDelay = 150;
    open('/journal-entries/new');
    await pick(1, 'صندوق الدولار');
    const rate = await cell('سعر الصرف', 1);
    fireEvent.change(rate, { target: { value: '3.80' } });
    await new Promise((resolve) => setTimeout(resolve, 300));
    expect(rate).toHaveValue('3.80');
  });

  it('amounts typed fast send one preview, and = waits for it', async () => {
    const { previews } = api(preview({ lines: [{ line_no: 1, base_debit: '100.0000', base_credit: '0.0000' }], total_debit: '100.0000', difference: '100.0000', balanced: false }));
    open('/journal-entries/new');
    await pick(1, 'الصندوق الرئيسي');
    await type('مدين', 1, '100');
    await pick(2, 'المبيعات');
    fireEvent.click(screen.getByRole('button', { name: 'إضافة سطر' }));
    await waitFor(async () => expect(within(await row(1)).getByText('100.00')).toBeInTheDocument());
    const before = previews.length;
    for (const value of ['6', '60']) await type('دائن', 2, value);
    // The last answer is for credit 0: `=` fills nothing until the answer for the lines as they are.
    const third = await cell('دائن', 3);
    fireEvent.keyDown(third, { key: '=' });
    expect(third).toHaveValue('');
    await waitFor(() => expect(previews.length).toBe(before + 1));
    await new Promise((resolve) => setTimeout(resolve, 500));
    expect(previews.length).toBe(before + 1);
    expect(previews.at(-1)!.lines[1]).toMatchObject({ credit: '60' });
  });

  it('= is refused on a line whose other side holds an amount', async () => {
    api(preview({ lines: [{ line_no: 1, base_debit: '100.0000', base_credit: '0.0000' }], total_debit: '150.0000', difference: '150.0000', balanced: false }));
    open('/journal-entries/new');
    await pick(1, 'الصندوق الرئيسي');
    await type('مدين', 1, '100');
    await pick(2, 'المبيعات');
    await type('مدين', 2, '50');
    await waitFor(async () => expect(within(await row(1)).getByText('100.00')).toBeInTheDocument());
    const credit = await cell('دائن', 2);
    fireEvent.keyDown(credit, { key: '=' });
    // 150 counts this line's own 50: filling it would leave the entry 50 short.
    expect(credit).toHaveValue('');
    expect(await cell('مدين', 2)).toHaveValue('50.00');
  });
});

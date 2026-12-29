import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { lastDays } from '@/lib/date';
import { slowQuestion } from '@/test/closing';
import { meAnswers, type MeAnswer } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S2-03 Currencies and exchange rates (docs/screens/S2.md, PK-04-P4-03), on the API of PK-04-P3-05 and
// P3-06 mocked as it answers: the currencies with their latest rate ("1.00000000" and no date for the
// base currency, decision 85); the rates of one currency, newest first, filtered by date; a rate of 0
// refused with `rate_invalid` on `rate`, a second rate on one date with `rate_date_taken` on
// `rate_date`, a rate for the base currency with `rate_invalid` on `currency_id`; switching off the
// base currency refused with 409 `base_currency_locked`. The server half of each example is
// backend/tests/Feature/Accounting/CurrenciesTest.php and ExchangeRatesTest.php.

beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});

type Currency = {
  id: number;
  code: string;
  name_ar: string;
  name_en: string;
  symbol: string;
  decimal_places: number;
  is_base: boolean;
  is_active: boolean;
  latest_rate: string | null;
  latest_rate_date: string | null;
};
type Rate = { id: number; currency_id: number; rate_date: string; rate: string; created_by: { id: number; name: string }; updated_at: string };

const ILS: Currency = { id: 1, code: 'ILS', name_ar: 'شيكل', name_en: 'Israeli Shekel', symbol: '₪', decimal_places: 2, is_base: true, is_active: true, latest_rate: '1.00000000', latest_rate_date: null };
const USD: Currency = { id: 2, code: 'USD', name_ar: 'دولار أمريكي', name_en: 'US Dollar', symbol: '$', decimal_places: 2, is_base: false, is_active: true, latest_rate: null, latest_rate_date: null };
const JOD: Currency = { id: 3, code: 'JOD', name_ar: 'دينار أردني', name_en: 'Jordanian Dinar', symbol: 'د.أ', decimal_places: 3, is_base: false, is_active: true, latest_rate: null, latest_rate_date: null };

const rate = (id: number, currency: number, date: string, value: string): Rate => ({
  id,
  currency_id: currency,
  rate_date: date,
  rate: value,
  created_by: { id: 1, name: 'سامر خليل' },
  updated_at: `${date}T08:00:00.000000Z`,
});

const ERROR = 'البيانات المدخلة غير صحيحة';
const RATE_INVALID = 'سعر الصرف يجب أن يكون أكبر من صفر، ولا يُدخل سعر لعملة الأساس';
const DATE_TAKEN = 'يوجد سعر لهذه العملة في هذا التاريخ';

function api(rates: Rate[] = [], { me = 'owner' as MeAnswer, currencies = [ILS, USD, JOD] } = {}) {
  const state = { currencies: currencies.map((c) => ({ ...c })), rates: rates.map((r) => ({ ...r })) };
  const sent: string[] = [];
  const currencyReads: URLSearchParams[] = [];
  const rateReads: URLSearchParams[] = [];
  const refuse = (code: string, field: string, message: string) => HttpResponse.json({ message: code === 'validation_failed' ? ERROR : message, code, errors: { [field]: [message] } }, { status: 422 });
  // The latest rate of each currency, as the list's subqueries read it.
  const withLatest = (c: Currency): Currency => {
    if (c.is_base) return { ...c, latest_rate: '1.00000000', latest_rate_date: null };
    const latest = state.rates.filter((r) => r.currency_id === c.id).sort((a, b) => b.rate_date.localeCompare(a.rate_date))[0];
    return { ...c, latest_rate: latest?.rate ?? null, latest_rate_date: latest?.rate_date ?? null };
  };
  const findCurrency = (id: unknown) => state.currencies.find((c) => String(c.id) === id)!;
  const checkRate = (currency: Currency, body: { rate_date: string; rate: string }, except?: number) => {
    if (currency.is_base) return refuse('rate_invalid', 'currency_id', RATE_INVALID);
    if (!/^\d{1,10}(\.\d{1,8})?$/.test(body.rate) || /^[0.]+$/.test(body.rate)) return refuse('rate_invalid', 'rate', RATE_INVALID);
    if (state.rates.some((r) => r.currency_id === currency.id && r.rate_date === body.rate_date && r.id !== except)) return refuse('rate_date_taken', 'rate_date', DATE_TAKEN);
    return null;
  };
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json(meAnswers[me])),
    http.get('*/api/v1/currencies', ({ request }) => {
      const q = new URL(request.url).searchParams;
      currencyReads.push(q);
      if ([...q.keys()].some((name) => name.startsWith('filter[') && name !== 'filter[is_active]')) return refuse('validation_failed', 'filter', 'تصفية غير معروفة');
      let rows = state.currencies.map(withLatest).sort((a, b) => a.code.localeCompare(b.code) * (q.get('sort') === '-code' ? -1 : 1));
      if (q.get('filter[is_active]')) rows = rows.filter((c) => c.is_active === (q.get('filter[is_active]') === '1'));
      return HttpResponse.json({ data: rows, meta: { page: 1, per_page: 100, total: rows.length } });
    }),
    http.post('*/api/v1/currencies', async ({ request }) => {
      const body = (await request.json()) as Currency;
      sent.push(`create ${body.code} ${body.decimal_places}`);
      if (state.currencies.some((c) => c.code === body.code)) return refuse('validation_failed', 'code', 'هذا الرمز مستخدم');
      const row = { ...body, id: state.currencies.length + 1, is_base: false, is_active: true, latest_rate: null, latest_rate_date: null };
      state.currencies.push(row);
      return HttpResponse.json({ data: withLatest(row) }, { status: 201 });
    }),
    http.put('*/api/v1/currencies/:id', async ({ params, request }) => {
      const row = findCurrency(params.id);
      const body = (await request.json()) as Record<string, unknown>;
      sent.push(`update ${row.id} ${Object.keys(body).sort().join(',')}`);
      Object.assign(row, body);
      return HttpResponse.json({ data: withLatest(row) });
    }),
    http.post('*/api/v1/currencies/:id/deactivate', ({ params }) => {
      const row = findCurrency(params.id);
      sent.push(`deactivate ${row.id}`);
      if (row.is_base) return HttpResponse.json({ message: 'لا يمكن تغيير عملة الأساس بعد تسجيل أول قيد', code: 'base_currency_locked' }, { status: 409 });
      row.is_active = false;
      return HttpResponse.json({ data: withLatest(row) });
    }),
    http.post('*/api/v1/currencies/:id/activate', ({ params }) => {
      const row = findCurrency(params.id);
      sent.push(`activate ${row.id}`);
      row.is_active = true;
      return HttpResponse.json({ data: withLatest(row) });
    }),
    http.get('*/api/v1/exchange-rates', ({ request }) => {
      const q = new URL(request.url).searchParams;
      rateReads.push(q);
      if ([...q.keys()].some((name) => name.startsWith('filter[') && !['filter[currency_id]', 'filter[date_from]', 'filter[date_to]'].includes(name))) {
        return refuse('validation_failed', 'filter', 'تصفية غير معروفة');
      }
      const from = q.get('filter[date_from]') ?? '';
      const to = q.get('filter[date_to]') ?? '9999-12-31';
      const rows = state.rates
        .filter((r) => String(r.currency_id) === q.get('filter[currency_id]') && r.rate_date >= from && r.rate_date <= to)
        .sort((a, b) => b.rate_date.localeCompare(a.rate_date));
      return HttpResponse.json({ data: rows, meta: { page: 1, per_page: 25, total: rows.length } });
    }),
    http.post('*/api/v1/exchange-rates', async ({ request }) => {
      const body = (await request.json()) as { currency_id: number; rate_date: string; rate: string };
      sent.push(`create rate ${body.currency_id} ${body.rate_date} ${body.rate}`);
      const refused = checkRate(findCurrency(String(body.currency_id)), body);
      if (refused) return refused;
      const row = rate(100 + state.rates.length, body.currency_id, body.rate_date, body.rate);
      state.rates.push(row);
      return HttpResponse.json({ data: row }, { status: 201 });
    }),
    http.put('*/api/v1/exchange-rates/:id', async ({ params, request }) => {
      const row = state.rates.find((r) => String(r.id) === params.id)!;
      const body = (await request.json()) as { rate_date: string; rate: string };
      sent.push(`update rate ${row.id} ${body.rate_date} ${body.rate}`);
      const refused = checkRate(findCurrency(String(row.currency_id)), body, row.id);
      if (refused) return refused;
      Object.assign(row, body);
      return HttpResponse.json({ data: row });
    }),
    http.delete('*/api/v1/exchange-rates/:id', ({ params }) => {
      sent.push(`delete rate ${String(params.id)}`);
      state.rates = state.rates.filter((r) => String(r.id) !== params.id);
      return HttpResponse.json({ data: { deleted: true } });
    }),
  );
  return { state, sent, currencyReads, rateReads };
}

function open(path = '/currencies') {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

// The first read of a file waits for the lazy route and its data; a loaded CI runner takes over a second, as the other screens' tables allow.
const currencyTable = () => screen.findByRole('table', { name: 'العملات' }, { timeout: 5000 });
const rateTable = () => screen.findByRole('table', { name: 'أسعار الصرف' }, { timeout: 5000 });
const bodyRows = (t: HTMLElement) => within(t).getAllByRole('row').filter((row) => row.closest('tbody'));
const currencyRow = async (code: string) => (await waitFor(async () => bodyRows(await currencyTable()).find((row) => row.textContent?.includes(code))!, { timeout: 5000 }))!;
const rateRow = async (text: string) => (await waitFor(async () => bodyRows(await rateTable()).find((row) => row.textContent?.includes(text))!, { timeout: 5000 }))!;
const openMenu = (row: HTMLElement) => {
  fireEvent.pointerDown(within(row).getByRole('button', { name: /^إجراءات/ }), { button: 0, ctrlKey: false });
  return screen.findByRole('menu');
};
const ratesPane = () => screen.findByRole('region', { name: /^أسعار/ });
const today = () => lastDays(1, 'Asia/Hebron').to;

describe('S2-03 Currencies and exchange rates', () => {
  it('Given USD, when a rate of `0` is saved, then it is refused with `rate_invalid` beside the rate', async () => {
    const { sent } = api([rate(1, 2, '2026-03-01', '3.65000000')]);
    open();
    fireEvent.click(await currencyRow('USD'));
    const pane = await ratesPane();
    fireEvent.click(await within(pane).findByRole('button', { name: 'سعر جديد' }));
    const dialog = await screen.findByRole('dialog', { name: 'سعر جديد' });
    fireEvent.change(within(dialog).getByLabelText(/^السعر/), { target: { value: '0' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));

    const field = within(dialog).getByLabelText(/^السعر/);
    await waitFor(() => expect(field).toHaveAttribute('aria-invalid', 'true'));
    expect(field).toHaveAccessibleDescription(expect.stringContaining(RATE_INVALID));
    // The dialog stays open with what was typed, and the focus on the refused field.
    expect(field).toHaveValue('0');
    expect(field).toHaveFocus();
    expect(sent).toEqual([`create rate 2 ${today()} 0`]);
  });

  it('Given a USD rate on 10/03/2026, when a second USD rate is saved for 10/03/2026, then it is refused with `rate_date_taken`', async () => {
    const { sent, state } = api([rate(1, 2, '2026-03-10', '3.65000000')]);
    open('/currencies/2/rates');
    const pane = await ratesPane();
    await rateRow('3.65000000');
    fireEvent.click(within(pane).getByRole('button', { name: 'سعر جديد' }));
    const dialog = await screen.findByRole('dialog', { name: 'سعر جديد' });
    fireEvent.change(within(dialog).getByLabelText(/^التاريخ/), { target: { value: '10/03/2026' } });
    fireEvent.change(within(dialog).getByLabelText(/^السعر/), { target: { value: '3.70' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));

    const date = within(dialog).getByLabelText(/^التاريخ/);
    await waitFor(() => expect(date).toHaveAttribute('aria-invalid', 'true'));
    expect(date).toHaveAccessibleDescription(expect.stringContaining(DATE_TAKEN));
    expect(sent).toEqual(['create rate 2 2026-03-10 3.70']);
    expect(state.rates).toHaveLength(1);
  });

  it('Given the base currency ILS, when its row is selected, then the rates pane has no "سعر جديد", and a direct `POST /api/v1/exchange-rates` for ILS is refused with `rate_invalid`', async () => {
    const { rateReads } = api();
    open();
    const ils = await currencyRow('ILS');
    expect(within(ils).getByText('عملة الأساس')).toBeInTheDocument();
    fireEvent.click(ils);
    const pane = await ratesPane();
    expect(await within(pane).findByText('سعر عملة الأساس 1 دائماً')).toBeInTheDocument();
    expect(within(pane).queryByRole('button', { name: 'سعر جديد' })).toBeNull();
    // The base currency has no rates to read; the direct POST is ExchangeRatesTest's.
    expect(rateReads).toHaveLength(0);
  });

  it('Given an entry posted with USD at 3.70 on 10/03/2026, when that day\'s rate is changed to 3.80, then the change is saved and the posted line still holds 3.70 (R-06)', async () => {
    // The server half (the stored line never recalculated) is backend/tests/Rules/R06Test.php. Here: the
    // used rate is not refused, and S2-07 shows the line's own stored rate and base amounts, never the rates table's.
    const { sent, state } = api([rate(1, 2, '2026-03-10', '3.70000000')]);
    const usdLine = (no: number, account: [number, string, string], debit: string | null, credit: string | null, base: [string, string]) => ({
      line_no: no,
      account: { id: account[0], code: account[1], name_ar: account[2], is_control: false },
      cost_center: null,
      description: null,
      currency: { id: 2, code: 'USD', decimal_places: 2 },
      exchange_rate: '3.70000000',
      debit,
      credit,
      base_debit: base[0],
      base_credit: base[1],
    });
    server.use(
      http.get('*/api/v1/settings/logo', () => new HttpResponse(null, { status: 404 })),
      http.get('*/api/v1/journal-entries/5', () =>
        HttpResponse.json({
          data: {
            id: 5,
            number: 'JV-2026-00005',
            entry_date: '2026-03-10',
            type: 'manual',
            status: 'posted',
            description: 'قبض بالدولار',
            reference: null,
            branch: { id: 1, name: 'الفرع الرئيسي' },
            period: { id: 3, name: 'آذار 2026' },
            fiscal_year: { id: 7, name: '2026' },
            source_type: null,
            source_id: null,
            source_number: null,
            reversal_of: null,
            reversed_by: null,
            total_debit: '370.0000',
            total_credit: '370.0000',
            created_by: { id: 1, name: 'سامر خليل' },
            posted_by: { id: 1, name: 'سامر خليل' },
            posted_at: '2026-03-10T09:30:00.000000Z',
            can: { update: false, post: false, reverse: true, delete: false },
            lines: [usdLine(1, [11, '1101', 'الصندوق الرئيسي'], '100.0000', null, ['370.0000', '0.0000']), usdLine(2, [41, '4101', 'المبيعات'], null, '100.0000', ['0.0000', '370.0000'])],
          },
        }),
      ),
    );
    const router = open('/currencies/2/rates');
    const menu = await openMenu(await rateRow('3.70000000'));
    fireEvent.click(within(menu).getByRole('menuitem', { name: 'تعديل' }));
    const dialog = await screen.findByRole('dialog', { name: 'تعديل سعر' });
    fireEvent.change(within(dialog).getByLabelText(/^السعر/), { target: { value: '3.80' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));
    expect(await screen.findByText('تم الحفظ')).toBeInTheDocument();
    expect(sent).toEqual(['update rate 1 2026-03-10 3.80']);
    expect(state.rates[0]!.rate).toBe('3.80');
    expect(await rateRow('3.80')).toBeDefined();

    // The posted entry still reads 3.70 and 370.00 on each line.
    await router.navigate('/journal-entries/5');
    const lines = await screen.findByRole('table', { name: 'سطور القيد' });
    const rows = within(lines).getAllByRole('row').filter((row) => row.closest('tbody'));
    expect(rows).toHaveLength(2);
    for (const row of rows) {
      expect(row).toHaveTextContent('3.7');
      expect(row).not.toHaveTextContent('3.8');
      expect(row).toHaveTextContent('370.00');
    }
  });

  it('Given ILS is the base currency, when its row menu opens, then it has no "تعطيل", and a direct `POST /api/v1/currencies/{id}/deactivate` for ILS is refused with `base_currency_locked`', async () => {
    const { sent } = api();
    open();
    const menu = await openMenu(await currencyRow('ILS'));
    expect(within(menu).getByRole('menuitem', { name: 'تعديل' })).toBeInTheDocument();
    expect(within(menu).queryByRole('menuitem', { name: 'تعطيل' })).toBeNull();
    fireEvent.keyDown(menu, { key: 'Escape' });
    const usd = await openMenu(await currencyRow('USD'));
    expect(within(usd).getByRole('menuitem', { name: 'تعطيل' })).toBeInTheDocument();
    // The direct call is CurrenciesTest's; the screen never sends it.
    expect(sent).toEqual([]);
  });

  it('lists each currency with its latest rate, and the base currency at 1 with no date', async () => {
    api([rate(1, 2, '2026-03-01', '3.60000000'), rate(2, 2, '2026-03-10', '3.65000000')]);
    open();
    const usd = await currencyRow('USD');
    expect(within(usd).getByText('3.65000000')).toHaveAttribute('dir', 'ltr');
    expect(within(usd).getByText('10/03/2026')).toBeInTheDocument();
    expect(within(usd).getByText('نشط')).toBeInTheDocument();
    const ils = await currencyRow('ILS');
    expect(within(ils).getByText('1.00000000')).toBeInTheDocument();
    // A foreign currency with no rate yet: a dash.
    expect(within(await currencyRow('JOD')).getAllByText('—').length).toBeGreaterThan(0);
  });

  it('selecting a currency shows its rates newest first, and Up and Down move the selection with the pane', async () => {
    const { rateReads } = api([rate(1, 2, '2026-03-01', '3.60000000'), rate(2, 2, '2026-03-10', '3.65000000'), rate(3, 3, '2026-03-05', '5.15000000')]);
    const router = open();
    // Sorted by code: ILS, JOD, USD.
    const jod = await currencyRow('JOD');
    fireEvent.click(jod);
    await waitFor(() => expect(router.state.location.pathname).toBe('/currencies/3/rates'));
    expect(jod).toHaveAttribute('aria-selected', 'true');
    await rateRow('5.15000000');
    expect(rateReads[0]?.get('filter[currency_id]')).toBe('3');
    expect(rateReads[0]?.get('sort')).toBe('-rate_date');

    jod.focus();
    fireEvent.keyDown(jod, { key: 'ArrowDown' });
    const usd = await currencyRow('USD');
    expect(usd).toHaveFocus();
    await waitFor(() => expect(router.state.location.pathname).toBe('/currencies/2/rates'));
    expect(usd).toHaveAttribute('aria-selected', 'true');
    expect(jod).toHaveAttribute('aria-selected', 'false');
    await rateRow('3.65000000');
    const shown = bodyRows(await rateTable()).map((row) => within(row).getByText(/^\d\.\d{8}$/).textContent);
    expect(shown).toEqual(['3.65000000', '3.60000000']);
    expect(within(await rateRow('3.65000000')).getByText('سامر خليل')).toBeInTheDocument();
  });

  it('a foreign currency with no rate says so and offers "سعر جديد", which opens on today and saves at the top', async () => {
    const { sent } = api();
    open('/currencies/3/rates');
    const pane = await ratesPane();
    expect(await within(pane).findByText('لا أسعار لهذه العملة بعد')).toBeInTheDocument();
    const add = within(pane).getAllByRole('button', { name: 'سعر جديد' });
    fireEvent.click(add[add.length - 1]!);
    const dialog = await screen.findByRole('dialog', { name: 'سعر جديد' });
    const [y, m, d] = today().split('-');
    expect(within(dialog).getByLabelText(/^التاريخ/)).toHaveValue(`${d}/${m}/${y}`);
    // The help line of conventions C2, read left to right where it names the currencies.
    expect(within(dialog).getByText(/وحدة واحدة من/)).toHaveTextContent('وحدة واحدة من JOD تساوي هذا العدد من ILS، عملة الأساس');
    const field = within(dialog).getByLabelText(/^السعر/);
    expect(field).toHaveAttribute('dir', 'ltr');
    expect(field).toHaveAttribute('inputmode', 'decimal');
    fireEvent.change(field, { target: { value: '5.1234' } });
    fireEvent.submit(field.closest('form')!);
    expect(await screen.findByText('تمت إضافة السعر')).toBeInTheDocument();
    expect(sent).toEqual([`create rate 3 ${today()} 5.1234`]);
    expect(await rateRow('5.1234')).toBeDefined();
    // "آخر سعر" of the currency follows, as the server reads it.
    await waitFor(async () => expect(within(await currencyRow('JOD')).getByText('5.1234')).toBeInTheDocument());
  });

  it('"سعر جديد" opens on the latest rate; editing a rate sends its date and rate', async () => {
    const { sent } = api([rate(1, 2, '2026-03-10', '3.65000000')]);
    open('/currencies/2/rates');
    const pane = await ratesPane();
    await rateRow('3.65000000');
    fireEvent.click(within(pane).getByRole('button', { name: 'سعر جديد' }));
    let dialog = await screen.findByRole('dialog', { name: 'سعر جديد' });
    expect(within(dialog).getByLabelText(/^السعر/)).toHaveValue('3.65000000');
    fireEvent.click(within(dialog).getByRole('button', { name: 'إلغاء' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

    const menu = await openMenu(await rateRow('3.65000000'));
    fireEvent.click(within(menu).getByRole('menuitem', { name: 'تعديل' }));
    dialog = await screen.findByRole('dialog', { name: 'تعديل سعر' });
    expect(within(dialog).getByLabelText(/^التاريخ/)).toHaveValue('10/03/2026');
    fireEvent.change(within(dialog).getByLabelText(/^السعر/), { target: { value: '3.80' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));
    expect(await screen.findByText('تم الحفظ')).toBeInTheDocument();
    expect(sent).toEqual(['update rate 1 2026-03-10 3.80']);
    expect(await rateRow('3.80')).toBeDefined();
  });

  it('deleting a rate asks first, saying posted documents keep their rate', async () => {
    const { sent } = api([rate(1, 2, '2026-03-10', '3.65000000'), rate(2, 2, '2026-03-11', '3.66000000')]);
    open('/currencies/2/rates');
    const menu = await openMenu(await rateRow('3.65000000'));
    fireEvent.click(within(menu).getByRole('menuitem', { name: 'حذف' }));
    const dialog = await screen.findByRole('alertdialog');
    expect(within(dialog).getByText('المستندات المرحَّلة تحتفظ بسعرها ولا تتأثر')).toBeInTheDocument();
    fireEvent.click(within(dialog).getByRole('button', { name: 'حذف' }));
    expect(await screen.findByText('تم حذف السعر')).toBeInTheDocument();
    expect(sent).toEqual(['delete rate 1']);
    await waitFor(async () => expect(bodyRows(await rateTable())).toHaveLength(1));
    await waitFor(async () => expect(await rateRow('3.66000000')).toHaveFocus());
  });

  it('a cancelled question keeps its words while it closes and gives the focus back to its own row', async () => {
    api([rate(1, 2, '2026-03-10', '3.65000000'), rate(2, 2, '2026-03-11', '3.66000000')]);
    open('/currencies/2/rates');
    const cancel = slowQuestion();
    fireEvent.click(within(await openMenu(await rateRow('3.65000000'))).getByRole('menuitem', { name: 'حذف' }));
    await cancel('10/03/2026');
    await waitFor(async () => expect(await rateRow('3.65000000')).toHaveFocus());
  });

  it('the date range filters the rates only; the currencies list never gets it', async () => {
    const { rateReads, currencyReads } = api([rate(1, 2, '2026-02-01', '3.60000000'), rate(2, 2, '2026-03-10', '3.65000000')]);
    open('/currencies/2/rates?filter[date_from]=2026-03-01&filter[date_to]=2026-03-31&filter[is_active]=1');
    await rateRow('3.65000000');
    expect(bodyRows(await rateTable())).toHaveLength(1);
    const last = rateReads.at(-1)!;
    expect(last.get('filter[date_from]')).toBe('2026-03-01');
    expect(last.get('filter[date_to]')).toBe('2026-03-31');
    expect(last.has('filter[is_active]')).toBe(false);
    await currencyRow('USD');
    expect(currencyReads.length).toBeGreaterThan(0);
    for (const read of currencyReads) expect([...read.keys()].filter((name) => name.startsWith('filter[date'))).toEqual([]);
    // The status filter of the address is the currencies list's own.
    expect(currencyReads.some((read) => read.get('filter[is_active]') === '1')).toBe(true);
  });

  it('adds a currency; a code taken shows beside the code, and the dialog keeps what was typed', async () => {
    const { sent } = api();
    open();
    fireEvent.click(await screen.findByRole('button', { name: 'عملة جديدة' }));
    const dialog = await screen.findByRole('dialog', { name: 'عملة جديدة' });
    expect(within(dialog).getByLabelText(/^الخانات العشرية/)).toHaveValue('2');
    fireEvent.change(within(dialog).getByLabelText(/^الرمز\*?$/), { target: { value: 'USD' } });
    fireEvent.change(within(dialog).getByLabelText(/^الاسم بالعربية/), { target: { value: 'يورو' } });
    fireEvent.change(within(dialog).getByLabelText(/^الاسم بالإنجليزية/), { target: { value: 'Euro' } });
    fireEvent.change(within(dialog).getByLabelText(/^الرمز المختصر/), { target: { value: '€' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));
    const code = within(dialog).getByLabelText(/^الرمز\*?$/);
    await waitFor(() => expect(code).toHaveAccessibleDescription(expect.stringContaining('هذا الرمز مستخدم')));
    expect(within(dialog).getByLabelText(/^الاسم بالعربية/)).toHaveValue('يورو');

    fireEvent.change(code, { target: { value: 'EUR' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));
    expect(await screen.findByText('تمت إضافة العملة')).toBeInTheDocument();
    expect(sent).toEqual(['create USD 2', 'create EUR 2']);
    expect(await currencyRow('EUR')).toBeDefined();
  });

  it('editing a currency shows its code and places locked and sends the three names only', async () => {
    const { sent } = api();
    open();
    const menu = await openMenu(await currencyRow('JOD'));
    fireEvent.click(within(menu).getByRole('menuitem', { name: 'تعديل' }));
    const dialog = await screen.findByRole('dialog', { name: 'تعديل عملة' });
    expect(within(dialog).getByLabelText(/^الرمز\*?$/)).toHaveValue('JOD');
    expect(within(dialog).getByLabelText(/^الرمز\*?$/)).toBeDisabled();
    expect(within(dialog).getByLabelText(/^الخانات العشرية/)).toHaveValue('3');
    expect(within(dialog).getByLabelText(/^الخانات العشرية/)).toBeDisabled();
    fireEvent.change(within(dialog).getByLabelText(/^الاسم بالعربية/), { target: { value: 'الدينار الأردني' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));
    expect(await screen.findByText('تم الحفظ')).toBeInTheDocument();
    expect(sent).toEqual(['update 3 name_ar,name_en,symbol']);
    expect(await currencyRow('الدينار الأردني')).toBeDefined();
  });

  it('a dialog with changes asks before it closes, and "إلغاء" there keeps them', async () => {
    api();
    open();
    fireEvent.click(await screen.findByRole('button', { name: 'عملة جديدة' }));
    const dialog = await screen.findByRole('dialog', { name: 'عملة جديدة' });
    fireEvent.change(within(dialog).getByLabelText(/^الاسم بالعربية/), { target: { value: 'يورو' } });
    fireEvent.keyDown(dialog, { key: 'Escape' });
    const ask = await screen.findByRole('alertdialog');
    fireEvent.click(within(ask).getByRole('button', { name: 'إلغاء' }));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
    expect(within(screen.getByRole('dialog', { name: 'عملة جديدة' })).getByLabelText(/^الاسم بالعربية/)).toHaveValue('يورو');
  });

  it('switching USD off turns its badge to معطَّل, and on again to نشط', async () => {
    const { sent } = api();
    open();
    fireEvent.click(within(await openMenu(await currencyRow('USD'))).getByRole('menuitem', { name: 'تعطيل' }));
    await waitFor(async () => expect(within(await currencyRow('USD')).getByText('معطَّل')).toBeInTheDocument());
    fireEvent.click(within(await openMenu(await currencyRow('USD'))).getByRole('menuitem', { name: 'تفعيل' }));
    await waitFor(async () => expect(within(await currencyRow('USD')).getByText('نشط')).toBeInTheDocument());
    expect(sent).toEqual(['deactivate 2', 'activate 2']);
  });

  it('the phone page of one currency has a back arrow to the currencies', async () => {
    api([rate(1, 2, '2026-03-10', '3.65000000')]);
    open('/currencies/2/rates');
    const pane = await ratesPane();
    expect(await within(pane).findByRole('heading', { name: 'أسعار دولار أمريكي' })).toBeInTheDocument();
    expect(within(pane).getByRole('link', { name: 'العودة إلى العملات' })).toHaveAttribute('href', '/currencies');
  });

  it('a failed read of the chosen currency shows an error with a retry in the pane, not "choose"', async () => {
    api([rate(1, 2, '2026-03-10', '3.65000000')]);
    let fail = true;
    // The pane's own read of the chosen currency is the one without a sort.
    server.use(
      http.get('/api/v1/currencies', ({ request }) => {
        if (fail && !new URL(request.url).searchParams.has('sort')) return HttpResponse.json({ message: 'down' }, { status: 500 });
        return undefined;
      }),
    );
    open('/currencies/2/rates');
    const pane = await ratesPane();
    // Two retries first (app/providers.tsx), about three seconds.
    const retry = await within(pane).findByRole('button', { name: 'إعادة المحاولة' }, { timeout: 6000 });
    expect(within(pane).queryByText('اختر عملة من القائمة لتظهر أسعارها هنا')).toBeNull();
    fail = false;
    fireEvent.click(retry);
    expect(await within(pane).findByRole('heading', { name: 'أسعار دولار أمريكي' })).toBeInTheDocument();
  });

  it('a rate and places typed on an Arabic keyboard are sent in Western digits', async () => {
    const { sent } = api([rate(1, 2, '2026-03-10', '3.65000000')]);
    open('/currencies/2/rates');
    const menu = await openMenu(await rateRow('3.65000000'));
    fireEvent.click(within(menu).getByRole('menuitem', { name: 'تعديل' }));
    let dialog = await screen.findByRole('dialog', { name: 'تعديل سعر' });
    fireEvent.change(within(dialog).getByLabelText(/^السعر/), { target: { value: '٣٫٨٠' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));
    expect(await screen.findByText('تم الحفظ')).toBeInTheDocument();
    expect(sent).toEqual(['update rate 1 2026-03-10 3.80']);

    fireEvent.click(await screen.findByRole('button', { name: 'عملة جديدة' }));
    dialog = await screen.findByRole('dialog', { name: 'عملة جديدة' });
    fireEvent.change(within(dialog).getByLabelText(/^الرمز\*?$/), { target: { value: 'EUR' } });
    fireEvent.change(within(dialog).getByLabelText(/^الاسم بالعربية/), { target: { value: 'يورو' } });
    fireEvent.change(within(dialog).getByLabelText(/^الاسم بالإنجليزية/), { target: { value: 'Euro' } });
    fireEvent.change(within(dialog).getByLabelText(/^الرمز المختصر/), { target: { value: '€' } });
    fireEvent.change(within(dialog).getByLabelText(/^الخانات العشرية/), { target: { value: '٣' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'حفظ' }));
    await waitFor(() => expect(sent).toContain('create EUR 3'));
  });

  it('choosing another currency drops the date range of the rates, and keeps the status filter', async () => {
    api([rate(1, 2, '2026-03-10', '3.65000000'), rate(2, 3, '2026-01-05', '5.15000000')]);
    const router = open('/currencies/2/rates?filter[date_from]=2026-03-01&filter[date_to]=2026-03-31&filter[is_active]=1');
    await rateRow('3.65000000');
    fireEvent.click(await currencyRow('JOD'));
    await waitFor(() => expect(router.state.location.pathname).toBe('/currencies/3/rates'));
    expect(router.state.location.search).toBe('?filter%5Bis_active%5D=1');
    expect(await rateRow('5.15000000')).toBeDefined();
  });

  describe('on a phone', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('the back arrow of a rates page opened from the list goes back in history, not forward', async () => {
      vi.stubGlobal('matchMedia', (query: string) => ({ matches: true, media: query, addEventListener: () => {}, removeEventListener: () => {} }));
      api([rate(1, 2, '2026-03-10', '3.65000000')]);
      const router = open();
      fireEvent.click(await currencyRow('USD'));
      await waitFor(() => expect(router.state.location.pathname).toBe('/currencies/2/rates'));
      expect(router.state.historyAction).toBe('PUSH');
      fireEvent.click(within(await ratesPane()).getByRole('link', { name: 'العودة إلى العملات' }));
      await waitFor(() => expect(router.state.location.pathname).toBe('/currencies'));
      expect(router.state.historyAction).toBe('POP');
    });
  });

  it('a read-only company sees both panes without any button or row menu', async () => {
    api([rate(1, 2, '2026-03-10', '3.65000000')], { me: 'read_only' });
    open('/currencies/2/rates');
    await rateRow('3.65000000');
    await currencyRow('USD');
    expect(screen.queryByRole('button', { name: 'عملة جديدة' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'سعر جديد' })).toBeNull();
    expect(screen.queryAllByRole('button', { name: /^إجراءات/ })).toHaveLength(0);
  });

  it('a viewer opening /currencies sees the 403 page', async () => {
    api([], { me: 'viewer' });
    open();
    expect(await screen.findByRole('heading', { name: /لا تملك صلاحية/ })).toBeInTheDocument();
  });
});

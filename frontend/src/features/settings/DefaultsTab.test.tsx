import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeAll, describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { meAnswers, type MeAnswer } from '@/test/mocks/me';
import { settingsAnswer } from '@/test/mocks/settings';
import { server } from '@/test/setup';

// The two default-tax pickers of S1-12's defaults tab (docs/screens/S1.md, PK-06-P4-05), on the API of
// PK-06-P3-02 mocked as it answers: `GET /api/v1/settings` gives the two ids, `GET /api/v1/taxes` the
// active taxes (there is no route for one tax), `PUT /api/v1/settings` takes an active tax or null and
// refuses any other on its key. The rest of the tab is in Page.test.tsx.

beforeAll(() => {
  Element.prototype.scrollIntoView ??= () => {};
});

const tax = (id: number, code: string, name: string) => ({ id, code, name, rate: '16.0000', sales_account: null, purchase_account: null, is_active: true, is_default_sales: id === 1, is_default_purchase: id === 1, in_use: false });
const TAXES = [tax(1, 'VAT16', 'ضريبة القيمة المضافة 16%'), tax(2, 'VAT0', 'معفاة')];

type Sent = { settings: Record<string, unknown> };

function api({ who = 'owner' as MeAnswer, refuse = null as Record<string, string[]> | null, sales = 1 as number | null } = {}) {
  const settings = { ...settingsAnswer.data.settings, default_sales_tax_id: sales } as Record<string, unknown>;
  const puts: Sent[] = [];
  const reads: URLSearchParams[] = [];
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json(meAnswers[who])),
    http.get('*/api/v1/settings', () => HttpResponse.json({ data: { ...settingsAnswer.data, settings } })),
    http.get('*/api/v1/taxes', ({ request }) => {
      const query = new URL(request.url).searchParams;
      reads.push(query);
      const search = query.get('search') ?? '';
      const rows = TAXES.filter((row) => row.code.includes(search) || row.name.includes(search));
      return HttpResponse.json({ data: rows, meta: { page: 1, per_page: 25, total: rows.length } });
    }),
    http.put('*/api/v1/settings', async ({ request }) => {
      const body = (await request.json()) as Sent;
      puts.push(body);
      if (refuse) return HttpResponse.json({ message: 'البيانات المدخلة غير صحيحة', code: 'validation_failed', errors: refuse }, { status: 422 });
      Object.assign(settings, body.settings);
      return HttpResponse.json({ data: { ...settingsAnswer.data, settings } });
    }),
  );
  return { puts, reads };
}

function open() {
  render(
    <Providers>
      <RouterProvider router={createMemoryRouter(createRoutes(), { initialEntries: ['/settings/defaults'] })} />
    </Providers>,
  );
}

// A picker with a value adds its code to the label in the box's name.
const sales = () => screen.findByRole('combobox', { name: /^ضريبة المبيعات الافتراضية/ });
const purchase = () => screen.findByRole('combobox', { name: /^ضريبة المشتريات الافتراضية/ });
const save = () => fireEvent.click(screen.getByRole('button', { name: 'حفظ' }));

describe('S1-12 defaults tab: the default taxes', () => {
  it('the two pickers open on the saved taxes and list the active ones', async () => {
    const { reads } = api();
    open();
    await waitFor(async () => expect(await sales()).toHaveValue('ضريبة القيمة المضافة 16%'));
    expect(await purchase()).toHaveValue('ضريبة القيمة المضافة 16%');
    fireEvent.click(await sales());
    expect(await screen.findByRole('option', { name: /معفاة/ })).toBeInTheDocument();
    expect(reads.length).toBeGreaterThan(0);
    expect(reads.every((query) => query.get('filter[is_active]') === '1')).toBe(true);
  });

  it('a tax picked and one emptied are saved, each under its key', async () => {
    const { puts } = api();
    open();
    await waitFor(async () => expect(await sales()).toHaveValue('ضريبة القيمة المضافة 16%'));
    fireEvent.click(await sales());
    fireEvent.click(await screen.findByRole('option', { name: /معفاة/ }));
    const box = await purchase();
    fireEvent.change(box, { target: { value: '' } });
    fireEvent.blur(box);
    save();
    await waitFor(() => expect(puts).toHaveLength(1));
    expect(puts[0]).toEqual({ settings: { default_sales_tax_id: 2, default_purchase_tax_id: null, fiscal_year_start_month: 1, require_two_factor: false } });
    // The form follows the server's answer.
    await waitFor(async () => expect(await sales()).toHaveValue('معفاة'));
    expect(await purchase()).toHaveValue('');
  });

  it('a tax refused by the server is said beside its picker, which takes the focus', async () => {
    const message = 'اختر ضريبة نشطة';
    api({ refuse: { 'settings.default_purchase_tax_id': [message] } });
    open();
    await waitFor(async () => expect(await purchase()).toHaveValue('ضريبة القيمة المضافة 16%'));
    save();
    await waitFor(async () => expect(await purchase()).toHaveAccessibleDescription(/اختر ضريبة نشطة$/));
    expect(within((await purchase()).closest('[data-field]') as HTMLElement).getByText(message)).toBeInTheDocument();
    await waitFor(async () => expect(await purchase()).toHaveFocus());
  });

  it('a company with no default tax opens on an empty picker', async () => {
    api({ sales: null });
    open();
    await waitFor(async () => expect(await purchase()).toHaveValue('ضريبة القيمة المضافة 16%'));
    expect(await sales()).toHaveValue('');
    expect(await sales()).toBeEnabled();
  });

  it('taxes that cannot be read say so, and saving keeps the saved ones', async () => {
    const { puts } = api();
    server.use(http.get('*/api/v1/taxes', () => HttpResponse.json({ message: 'خطأ', code: 'server_error' }, { status: 500 })));
    open();
    expect(await screen.findAllByText('تعذّر تحميل الضرائب')).toHaveLength(2);
    expect(await sales()).toBeDisabled();
    save();
    await waitFor(() => expect(puts).toHaveLength(1));
    expect(puts[0]!.settings).toMatchObject({ default_sales_tax_id: 1, default_purchase_tax_id: 1 });
  });

  it('a later read of the taxes that fails keeps the values and the boxes open', async () => {
    api();
    open();
    await waitFor(async () => expect(await sales()).toHaveValue('ضريبة القيمة المضافة 16%'));
    let failed = 0;
    server.use(
      http.get('*/api/v1/taxes', () => {
        failed += 1;
        return HttpResponse.json({ message: 'خطأ', code: 'server_error' }, { status: 500 });
      }),
    );
    // Back to the window: the list is read again, three times before it counts as failed (1 s, then 2 s apart).
    fireEvent(window, new Event('visibilitychange'));
    await waitFor(() => expect(failed).toBe(3));
    await act(() => new Promise((resolve) => setTimeout(resolve, 50)));
    expect(await sales()).toHaveValue('ضريبة القيمة المضافة 16%');
    expect(await sales()).toBeEnabled();
    expect(screen.queryByText('تعذّر تحميل الضرائب')).not.toBeInTheDocument();
  });

  it('a read-only company sees them locked', async () => {
    api({ who: 'read_only' });
    open();
    await waitFor(async () => expect(await sales()).toHaveValue('ضريبة القيمة المضافة 16%'));
    expect(await sales()).toBeDisabled();
    expect(await purchase()).toBeDisabled();
  });
});

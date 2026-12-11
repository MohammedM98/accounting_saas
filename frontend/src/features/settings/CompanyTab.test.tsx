import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeAll, describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { settingsAnswer } from '@/test/mocks/settings';
import { server } from '@/test/setup';

// S1-12 Company settings, the company data tab (docs/screens/S1.md, PK-03-P4-02), on the API of
// PK-03-P3-04 and P3-05 mocked as it answers: `GET` and `PUT /api/v1/settings`, and the logo routes,
// which refuse a file over 5 MB or not PNG or JPEG by its content with 422 `file_invalid`. The server
// half of each example is backend/tests/Feature/Core/SettingsTest.php and LogoTest.php.
// `base_currency_locked` is the server's (PK-05-P3-09, decision 123): true once the company has any
// entry, a draft included; its half is SettingsTest.php too.

beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});

type Answer = typeof settingsAnswer.data;

function api({ locked = false, logo = true, lockOnSave = false } = {}) {
  const state: { answer: Answer } = {
    answer: { ...settingsAnswer.data, settings: { ...settingsAnswer.data.settings, logo_url: logo ? '/api/v1/settings/logo' : '' }, base_currency_locked: locked },
  };
  const sent: { method: string; body: unknown }[] = [];
  server.use(
    http.get('*/api/v1/settings', () => HttpResponse.json({ data: state.answer })),
    http.put('*/api/v1/settings', async ({ request }) => {
      const body = (await request.json()) as { company: Partial<Answer['company']>; settings: Partial<Answer['settings']> };
      sent.push({ method: 'PUT', body });
      // An entry, a draft included, was saved elsewhere after the tab opened (V-09, decision 123).
      if (lockOnSave && body.company.base_currency_code !== state.answer.company.base_currency_code) {
        state.answer = { ...state.answer, base_currency_locked: true };
        return HttpResponse.json({ message: 'لا يمكن تغيير عملة الأساس بعد تسجيل أول قيد', code: 'base_currency_locked' }, { status: 409 });
      }
      state.answer = {
        ...state.answer,
        company: { ...state.answer.company, ...body.company },
        settings: { ...state.answer.settings, ...body.settings },
      };
      return HttpResponse.json({ data: state.answer });
    }),
    http.delete('*/api/v1/settings/logo', () => {
      sent.push({ method: 'DELETE logo', body: null });
      state.answer = { ...state.answer, settings: { ...state.answer.settings, logo_url: '' } };
      return HttpResponse.json({ data: { deleted: true } });
    }),
    http.post('*/api/v1/settings/logo', () => {
      sent.push({ method: 'POST logo', body: null });
      return HttpResponse.json({ message: 'الملف يجب أن يكون PDF أو صورة JPEG أو PNG بحجم 5 ميغابايت أو أقل', code: 'file_invalid' }, { status: 422 });
    }),
  );
  return { state, sent };
}

function open(path = '/settings/company') {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

const currency = () => screen.findByRole('combobox', { name: /^عملة الأساس/ });

describe('S1-12 Company settings, the company data tab', () => {
  it('changing the base currency before any entry saves it', async () => {
    const { sent, state } = api();
    open();
    const select = await currency();
    expect(select).toHaveTextContent('ILS');
    expect(select).toBeEnabled();
    fireEvent.click(select);
    fireEvent.keyDown(select, { key: 'Enter' });
    fireEvent.click(await screen.findByRole('option', { name: /USD/ }));
    fireEvent.click(screen.getByRole('button', { name: 'حفظ' }));

    expect(await screen.findByText('تم الحفظ')).toBeInTheDocument();
    expect(sent).toHaveLength(1);
    expect(sent[0]?.body).toMatchObject({ company: { base_currency_code: 'USD', name: 'شركة النور للتجارة' }, settings: { company_email: 'info@alnoor.ps' } });
    // The tab sends only its own fields (decision 69 refuses the others).
    const body = sent[0]?.body as { company: object; settings: object };
    expect(Object.keys(body.company).sort()).toEqual(['base_currency_code', 'legal_name', 'name', 'tax_number']);
    expect(Object.keys(body.settings).sort()).toEqual(['company_address', 'company_email', 'company_phone', 'invoice_footer']);
    expect(state.answer.company.base_currency_code).toBe('USD');
    expect(await currency()).toHaveTextContent('USD');
  });

  it('the base currency offers the active currencies of GET /api/v1/currencies (decision 75)', async () => {
    const reads: URLSearchParams[] = [];
    api();
    server.use(
      http.get('*/api/v1/currencies', ({ request }) => {
        reads.push(new URL(request.url).searchParams);
        const rows = [
          { id: 1, code: 'ILS', name_ar: 'شيكل', is_active: true },
          { id: 4, code: 'EUR', name_ar: 'يورو', is_active: true },
          { id: 2, code: 'USD', name_ar: 'دولار أمريكي', is_active: true },
        ];
        return HttpResponse.json({ data: rows, meta: { page: 1, per_page: 100, total: rows.length } });
      }),
    );
    open();
    const select = await currency();
    await waitFor(() => expect(reads).toHaveLength(1));
    fireEvent.click(select);
    fireEvent.keyDown(select, { key: 'Enter' });
    // Each by its code and Arabic name, as the account form's select (decision 88); JOD was switched off.
    await waitFor(() => expect(screen.getAllByRole('option').map((option) => option.textContent)).toEqual(['ILS — شيكل', 'EUR — يورو', 'USD — دولار أمريكي']));
    expect(reads[0]?.get('filter[is_active]')).toBe('1');
  });

  it('a failed read of the currencies says so under the base currency, with a retry', async () => {
    api();
    let fail = true;
    server.use(
      http.get('*/api/v1/currencies', () =>
        fail
          ? HttpResponse.json({ message: 'down' }, { status: 500 })
          : HttpResponse.json({ data: [{ id: 2, code: 'USD', name_ar: 'دولار أمريكي', is_active: true }], meta: { page: 1, per_page: 100, total: 1 } }),
      ),
    );
    open();
    await currency();
    // Two retries first (app/providers.tsx), about three seconds.
    const retry = await screen.findByRole('button', { name: 'إعادة المحاولة' }, { timeout: 6000 });
    expect(screen.getByText('تعذّر تحميل العملات، فلا تظهر إلا العملة المحفوظة')).toBeInTheDocument();
    fail = false;
    fireEvent.click(retry);
    await waitFor(() => expect(screen.queryByRole('button', { name: 'إعادة المحاولة' })).toBeNull());
    const select = await currency();
    fireEvent.click(select);
    fireEvent.keyDown(select, { key: 'Enter' });
    await waitFor(() => expect(screen.getAllByRole('option').map((option) => option.textContent)).toContain('USD — دولار أمريكي'));
  });

  it('the base currency is disabled when locked', async () => {
    api({ locked: true });
    open();
    const select = await currency();
    expect(select).toBeDisabled();
    expect(screen.getByText('لا تتغير بعد تسجيل أول قيد')).toBeInTheDocument();
    // The other fields stay open.
    expect(screen.getByLabelText(/اسم الشركة التجاري/)).toBeEnabled();
    // Read-only fields are text, not inputs.
    expect(screen.getByText('PS')).toBeInTheDocument();
    expect(screen.getByText('Asia/Hebron')).toBeInTheDocument();
  });

  it('a 6 MB logo shows file_invalid', async () => {
    const { sent } = api();
    open();
    await screen.findByRole('button', { name: 'رفع الشعار' });
    const input = document.querySelector<HTMLInputElement>('input[type=file]')!;
    const big = new File([new Uint8Array(6 * 1024 * 1024)], 'logo.png', { type: 'image/png' });
    fireEvent.change(input, { target: { files: [big] } });

    const field = (await screen.findByText('الشعار صورة PNG أو JPEG بحجم 5 ميغابايت وأبعاد 4096 × 4096 بكسل على الأكثر')).closest('[data-field]') as HTMLElement;
    expect(field).toHaveAttribute('data-field', 'logo');
    // The hint names both limits of the server (decision 78).
    expect(within(field).getByText('صورة PNG أو JPEG، 5 ميغابايت و4096 × 4096 بكسل على الأكثر')).toBeInTheDocument();
    // Refused before it is sent: six megabytes never leave the browser.
    expect(sent).toEqual([]);
    // The logo shown before stays.
    expect(within(field).getByRole('img', { name: /شعار/ })).toBeInTheDocument();
  });

  it('a PDF renamed logo.png shows the refusal of the server', async () => {
    const { sent } = api({ logo: false });
    open();
    await screen.findByRole('button', { name: 'رفع الشعار' });
    const input = document.querySelector<HTMLInputElement>('input[type=file]')!;
    const pdf = new File(['%PDF-1.4'], 'logo.png', { type: 'image/png' });
    fireEvent.change(input, { target: { files: [pdf] } });
    expect(await screen.findByText('الشعار صورة PNG أو JPEG بحجم 5 ميغابايت وأبعاد 4096 × 4096 بكسل على الأكثر')).toBeInTheDocument();
    await waitFor(() => expect(sent).toEqual([{ method: 'POST logo', body: null }]));
    expect(screen.queryByRole('button', { name: 'إزالة' })).not.toBeInTheDocument();
  });

  it('Ctrl+S saves the open tab', async () => {
    const { sent } = api();
    open();
    const name = await screen.findByLabelText(/اسم الشركة التجاري/);
    fireEvent.change(name, { target: { value: 'النور' } });
    fireEvent.keyDown(name, { key: 's', ctrlKey: true });
    expect(await screen.findByText('تم الحفظ')).toBeInTheDocument();
    expect(sent[0]?.body).toMatchObject({ company: { name: 'النور' } });
  });

  it('Given only a draft entry, when the tab opens, then the base currency is disabled on the server\'s base_currency_locked, with the line the server\'s refusal matches', async () => {
    // Nothing posted yet: the lock is the server's flag alone, never worked out on the screen.
    api({ locked: true });
    open();
    const select = await currency();
    expect(select).toBeDisabled();
    expect(select).toHaveAccessibleDescription(expect.stringContaining('لا تتغير بعد تسجيل أول قيد'));
    expect(screen.queryByText(/ترحيل أول قيد/)).toBeNull();
  });

  it('a base currency locked after the tab opened goes back, and the next save keeps the stored one', async () => {
    const { sent } = api({ lockOnSave: true });
    open();
    const select = await currency();
    fireEvent.click(select);
    fireEvent.keyDown(select, { key: 'Enter' });
    fireEvent.click(await screen.findByRole('option', { name: /USD/ }));
    fireEvent.click(screen.getByRole('button', { name: 'حفظ' }));
    expect(await screen.findByText('لا يمكن تغيير عملة الأساس بعد تسجيل أول قيد')).toBeInTheDocument();
    await waitFor(() => expect(screen.getByRole('combobox', { name: /^عملة الأساس/ })).toBeDisabled());
    expect(screen.getByRole('combobox', { name: /^عملة الأساس/ })).toHaveTextContent('ILS');

    fireEvent.change(screen.getByLabelText(/اسم الشركة التجاري/), { target: { value: 'النور' } });
    fireEvent.click(screen.getByRole('button', { name: 'حفظ' }));
    await waitFor(() => expect(sent).toHaveLength(2));
    expect(sent[1]?.body).toMatchObject({ company: { name: 'النور', base_currency_code: 'ILS' } });
  });

  it('removing the logo asks first, empties the preview and gives the focus to "رفع"', async () => {
    const { sent } = api();
    open();
    fireEvent.click(await screen.findByRole('button', { name: 'إزالة الشعار' }));
    const dialog = await screen.findByRole('alertdialog');
    fireEvent.click(within(dialog).getByRole('button', { name: 'إزالة' }));
    expect(await screen.findByText('لا يوجد شعار')).toBeInTheDocument();
    expect(sent).toEqual([{ method: 'DELETE logo', body: null }]);
    await waitFor(() => expect(screen.getByRole('button', { name: 'رفع الشعار' })).toHaveFocus());
  });

  it('a logo that does not load shows that there is none', async () => {
    api();
    open();
    fireEvent.error(await screen.findByRole('img', { name: /شعار/ }));
    expect(screen.getByText('لا يوجد شعار')).toBeInTheDocument();
  });

  it('Ctrl+S on an Arabic layout saves too, and not from a dialog', async () => {
    const { sent } = api();
    open();
    const name = await screen.findByLabelText(/اسم الشركة التجاري/);
    fireEvent.click(screen.getByRole('button', { name: 'إزالة الشعار' }));
    fireEvent.keyDown(await screen.findByRole('alertdialog'), { key: 's', code: 'KeyS', ctrlKey: true });
    fireEvent.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'إلغاء' }));
    // A save is sent after the cookie request: give a wrong one the time to arrive.
    await new Promise((resolve) => setTimeout(resolve, 100));
    expect(sent).toEqual([]);
    fireEvent.change(name, { target: { value: 'النور' } });
    fireEvent.keyDown(name, { key: 'س', code: 'KeyS', ctrlKey: true });
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0]?.body).toMatchObject({ company: { name: 'النور' } });
  });
});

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

beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});

type Answer = typeof settingsAnswer.data;

function api({ locked = false, logo = true } = {}) {
  const state: { answer: Answer } = {
    answer: { ...settingsAnswer.data, settings: { ...settingsAnswer.data.settings, logo_url: logo ? '/api/v1/settings/logo' : '' }, base_currency_locked: locked },
  };
  const sent: { method: string; body: unknown }[] = [];
  server.use(
    http.get('*/api/v1/settings', () => HttpResponse.json({ data: state.answer })),
    http.put('*/api/v1/settings', async ({ request }) => {
      const body = (await request.json()) as { company: Partial<Answer['company']>; settings: Partial<Answer['settings']> };
      sent.push({ method: 'PUT', body });
      state.answer = {
        ...state.answer,
        company: { ...state.answer.company, ...body.company },
        settings: { ...state.answer.settings, ...body.settings },
      };
      return HttpResponse.json({ data: state.answer });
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

  it('the base currency is disabled when locked', async () => {
    api({ locked: true });
    open();
    const select = await currency();
    expect(select).toBeDisabled();
    expect(screen.getByText('لا تتغير بعد ترحيل أول قيد')).toBeInTheDocument();
    // The other fields stay open.
    expect(screen.getByLabelText(/اسم الشركة التجاري/)).toBeEnabled();
    // Read-only fields are text, not inputs.
    expect(screen.getByText('PS')).toBeInTheDocument();
    expect(screen.getByText('Asia/Hebron')).toBeInTheDocument();
  });

  it('a 6 MB logo shows file_invalid', async () => {
    const { sent } = api();
    open();
    const input = await screen.findByLabelText('رفع الشعار');
    const big = new File([new Uint8Array(6 * 1024 * 1024)], 'logo.png', { type: 'image/png' });
    fireEvent.change(input, { target: { files: [big] } });

    const field = (await screen.findByText('الشعار صورة PNG أو JPEG بحجم 5 ميغابايت أو أقل')).closest('[data-field]') as HTMLElement;
    expect(field).toHaveAttribute('data-field', 'logo');
    // Refused before it is sent: six megabytes never leave the browser.
    expect(sent).toEqual([]);
    // The logo shown before stays.
    expect(within(field).getByRole('img', { name: /شعار/ })).toBeInTheDocument();
  });

  it('a PDF renamed logo.png shows the refusal of the server', async () => {
    const { sent } = api({ logo: false });
    open();
    const input = await screen.findByLabelText('رفع الشعار');
    const pdf = new File(['%PDF-1.4'], 'logo.png', { type: 'image/png' });
    fireEvent.change(input, { target: { files: [pdf] } });
    expect(await screen.findByText('الشعار صورة PNG أو JPEG بحجم 5 ميغابايت أو أقل')).toBeInTheDocument();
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
});

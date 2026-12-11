import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeAll, describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import type { Me } from '@/lib/permissions';
import { meAnswers, type MeAnswer } from '@/test/mocks/me';
import { sequencesAnswer, settingsAnswer } from '@/test/mocks/settings';
import { server } from '@/test/setup';

// S1-12 Company settings (docs/screens/S1.md, PK-03-P4-03): the five acceptance examples of part 8 by
// name, then the numbering and defaults tabs and the link to the next step of F2, on the API of
// PK-03-P3-04 and P3-05 mocked as it answers. The base-currency lock is V-09's, which PK-05 builds:
// until then a posted entry is mocked as `base_currency_locked` true. The server half of each example
// is backend/tests/Feature/Core/SettingsTest.php, LogoTest.php, DocumentSequencesTest.php and
// TwoFactorTest.php.

beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});

afterEach(() => localStorage.clear());

type Answer = typeof settingsAnswer.data;
type Body = { company?: Partial<Answer['company']>; settings?: Partial<Answer['settings']> };

/** The settings API, and `/me` following the stored `require_two_factor`, as `MeResource` reads it. */
function api({ locked = false, who = 'owner' as MeAnswer, twoFactor = true, sequences = sequencesAnswer.data as unknown[], years = [] as { id: number; name: string }[] } = {}) {
  const state: { answer: Answer; who: MeAnswer; twoFactor: boolean; locked: boolean } = {
    answer: { ...settingsAnswer.data, settings: { ...settingsAnswer.data.settings }, base_currency_locked: locked },
    who,
    twoFactor,
    locked,
  };
  const sent: { method: string; url: string; body: Body | null }[] = [];
  server.use(
    http.get('*/api/v1/me', () => {
      const me: Me = structuredClone(meAnswers[state.who].data);
      me.require_two_factor = state.answer.settings.require_two_factor;
      me.user.two_factor_enabled = state.twoFactor;
      return HttpResponse.json({ data: me });
    }),
    http.get('*/api/v1/settings', () => {
      if (!meAnswers[state.who].data.abilities.includes('settings.manage')) return HttpResponse.json({ message: 'لا تملك صلاحية هذا الإجراء', code: 'forbidden' }, { status: 403 });
      return HttpResponse.json({ data: { ...state.answer, base_currency_locked: state.locked } });
    }),
    // The fiscal years of the shell's switch and of the numbering tab's select (PK-04-P4-04), newest first.
    http.get('*/api/v1/fiscal-years', () =>
      HttpResponse.json({
        data: years.map(({ id, name }) => ({ id, name, start_date: `${name}-01-01`, end_date: `${name}-12-31`, status: 'open', closed_at: null, closed_by: null, closing_entry: null })),
        meta: { page: 1, per_page: 100, total: years.length, next_year: { name: '', start_date: '', end_date: '' } },
      }),
    ),
    http.get('*/api/v1/document-sequences', ({ request }) => {
      sent.push({ method: 'GET', url: request.url, body: null });
      return HttpResponse.json({ data: sequences });
    }),
    http.put('*/api/v1/settings', async ({ request }) => {
      const body = (await request.json()) as Body;
      sent.push({ method: 'PUT', url: request.url, body });
      // V-09: the base currency does not move once an entry exists, a draft included (decision 123).
      if (state.locked && body.company?.base_currency_code && body.company.base_currency_code !== state.answer.company.base_currency_code) {
        return HttpResponse.json({ message: 'لا يمكن تغيير عملة الأساس بعد تسجيل أول قيد', code: 'base_currency_locked' }, { status: 409 });
      }
      // Decision 70: no turning it on without two-factor of one's own.
      if (body.settings?.require_two_factor && !state.answer.settings.require_two_factor && !state.twoFactor) {
        return HttpResponse.json(
          { message: 'البيانات المدخلة غير صحيحة', code: 'validation_failed', errors: { 'settings.require_two_factor': ['فعّل التحقق الثنائي لحسابك أولاً'] } },
          { status: 422 },
        );
      }
      state.answer = {
        ...state.answer,
        company: { ...state.answer.company, ...body.company },
        settings: { ...state.answer.settings, ...body.settings },
      };
      return HttpResponse.json({ data: { ...state.answer, base_currency_locked: state.locked } });
    }),
    http.post('*/api/v1/settings/logo', () => {
      sent.push({ method: 'POST logo', url: '', body: null });
      return HttpResponse.json({ message: 'الملف يجب أن يكون PDF أو صورة JPEG أو PNG بحجم 5 ميغابايت أو أقل', code: 'file_invalid' }, { status: 422 });
    }),
  );
  return { state, sent, puts: () => sent.filter((call) => call.method === 'PUT') };
}

function open(path: string) {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

const save = () => fireEvent.click(screen.getByRole('button', { name: 'حفظ' }));

async function choose(combobox: HTMLElement, option: RegExp | string) {
  fireEvent.click(combobox);
  fireEvent.keyDown(combobox, { key: 'Enter' });
  fireEvent.click(await screen.findByRole('option', { name: option }));
}

describe('S1-12 Company settings', () => {
  it('Given no booked entry yet, when the owner changes the base currency to USD, then it is saved and USD becomes the is_base currency', async () => {
    const { state, puts } = api();
    open('/settings/company');
    await choose(await screen.findByRole('combobox', { name: /^عملة الأساس/ }), /USD/);
    save();

    expect(await screen.findByText('تم الحفظ')).toBeInTheDocument();
    expect(puts()[0]?.body).toMatchObject({ company: { base_currency_code: 'USD' } });
    expect(state.answer.company.base_currency_code).toBe('USD');
    expect(screen.getByRole('combobox', { name: /^عملة الأساس/ })).toHaveTextContent('USD');
  });

  it('Given a posted entry, when the tab opens, then the base currency is disabled, and a PUT with a new base_currency_code is refused with base_currency_locked', async () => {
    // An entry posted after the tab opened: the save is refused, and the select locks.
    const { state, puts } = api();
    open('/settings/company');
    await choose(await screen.findByRole('combobox', { name: /^عملة الأساس/ }), /USD/);
    state.locked = true;
    save();
    expect(await screen.findByText('لا يمكن تغيير عملة الأساس بعد تسجيل أول قيد')).toBeInTheDocument();
    await waitFor(() => expect(screen.getByRole('combobox', { name: /^عملة الأساس/ })).toBeDisabled());
    expect(state.answer.company.base_currency_code).toBe('ILS');
    expect(puts()).toHaveLength(1);
    cleanup();

    // The tab opened after the entry: disabled from the start, with its line.
    api({ locked: true });
    open('/settings/company');
    expect(await screen.findByRole('combobox', { name: /^عملة الأساس/ })).toBeDisabled();
    expect(screen.getByText('لا تتغير بعد تسجيل أول قيد')).toBeInTheDocument();
  });

  it('Given a logo of 6 MB, when it is uploaded, then it is refused with file_invalid', async () => {
    const { sent } = api();
    open('/settings/company');
    await screen.findByRole('button', { name: 'رفع الشعار' });
    const input = document.querySelector<HTMLInputElement>('input[type=file]')!;
    fireEvent.change(input, { target: { files: [new File([new Uint8Array(6 * 1024 * 1024)], 'logo.png', { type: 'image/png' })] } });

    expect(await screen.findByText('الشعار صورة PNG أو JPEG بحجم 5 ميغابايت وأبعاد 4096 × 4096 بكسل على الأكثر')).toBeInTheDocument();
    expect(sent.filter((call) => call.method === 'POST logo')).toEqual([]);
  });

  it('Given the owner turns require_two_factor on, when a user without two-factor opens any page, then the two-factor tab of S1-07 opens', async () => {
    // The owner, with two-factor of their own (decision 70), turns it on in the defaults tab.
    const { state, puts } = api();
    open('/settings/defaults');
    const required = await screen.findByRole('switch', { name: /إلزام التحقق الثنائي/ });
    expect(required).not.toBeChecked();
    fireEvent.click(required);
    save();
    expect(await screen.findByText('تم الحفظ')).toBeInTheDocument();
    expect(puts()[0]?.body).toEqual({ settings: { fiscal_year_start_month: 1, require_two_factor: true } });
    expect(state.answer.settings.require_two_factor).toBe(true);
    // The owner has two-factor: they stay on the page.
    expect(screen.getByRole('switch', { name: /إلزام التحقق الثنائي/ })).toBeChecked();
    cleanup();

    // An accountant without two-factor, on any page.
    state.who = 'accountant';
    state.twoFactor = false;
    const router = open('/journal-entries');
    await waitFor(() => expect(router.state.location.pathname).toBe('/account/two-factor'));
    // Shown, not only routed: a navigation started while the redirect is still rendering lands on the
    // same redirect, which does not run again (it was lost about once in 20 runs on a busy machine).
    await screen.findByRole('tablist', { name: 'أقسام حسابي' });
    act(() => void router.navigate('/settings'));
    await waitFor(() => expect(router.state.location.pathname).toBe('/account/two-factor'));
    expect(await screen.findByRole('tablist', { name: 'أقسام حسابي' })).toBeInTheDocument();
  });

  it('Given an accountant, when they open /settings, then the 403 page shows (refused)', async () => {
    const { sent } = api({ who: 'accountant' });
    open('/settings');
    expect(await screen.findByRole('heading', { name: 'لا تملك صلاحية لفتح هذه الصفحة' })).toBeInTheDocument();
    expect(screen.queryByRole('tablist')).not.toBeInTheDocument();
    expect(sent).toEqual([]);
  });

  it("the numbering tab lists the seven series of the shell's year, read-only, and its select reads another year", async () => {
    localStorage.setItem(`shell.year.${meAnswers.owner.data.user.id}`, '3');
    const { sent } = api({ years: [{ id: 4, name: '2027' }, { id: 3, name: '2026' }] });
    open('/settings/numbering');
    const table = await screen.findByRole('table', { name: 'ترقيم المستندات' });
    await within(table).findByText('SI-2026-00125');
    const rows = within(table).getAllByRole('row').slice(1);
    expect(rows.map((row) => within(row).getAllByRole('cell')[0]?.textContent)).toEqual([
      'قيد يومية',
      'فاتورة مبيعات',
      'فاتورة مشتريات',
      'مرتجع مبيعات',
      'مرتجع مشتريات',
      'سند قبض',
      'سند صرف',
    ]);
    expect(within(rows[1]!).getByText('SI')).toBeInTheDocument();
    expect(within(rows[1]!).getByText('2026')).toBeInTheDocument();
    expect(within(rows[1]!).getByText('125')).toBeInTheDocument();
    expect(within(rows[1]!).getByText('SI-2026-00125').closest('[dir=ltr]')).not.toBeNull();
    expect(screen.getByText('تُعطى الأرقام عند الترحيل أو الاعتماد فقط، بلا فجوات')).toBeInTheDocument();
    // Read-only (screens S1, point 14): no "حفظ". The year select opens on the shell's year (decision 76).
    expect(screen.queryByRole('button', { name: 'حفظ' })).not.toBeInTheDocument();
    const select = within(screen.getByRole('tabpanel')).getByRole('combobox', { name: 'السنة المالية' });
    expect(select).toHaveTextContent('2026');
    const series = () => sent.filter((call) => call.url.includes('document-sequences')).map((call) => new URL(call.url).searchParams.get('filter[series]'));
    expect(series()).toEqual(['2026']);
    fireEvent.keyDown(select, { key: 'Enter' });
    fireEvent.click(screen.getByRole('option', { name: '2027' }));
    await waitFor(() => expect(series()).toEqual(['2026', '2027']));
  });

  it('the numbering tab before the first fiscal year says so, with the link to the fiscal years', async () => {
    const { sent } = api({ sequences: [] });
    open('/settings/numbering');
    expect(await screen.findByText('تظهر الأرقام بعد إنشاء أول سنة مالية')).toBeInTheDocument();
    // No year to choose: no select, and the server answers the year that contains today (decision 71).
    expect(within(screen.getByRole('tabpanel')).queryByRole('combobox')).not.toBeInTheDocument();
    expect(sent.filter((call) => call.url.includes('document-sequences')).map((call) => new URL(call.url).searchParams.has('filter[series]'))).toEqual([false]);
    expect(screen.getByRole('link', { name: 'السنوات المالية' })).toHaveAttribute('href', '/fiscal-years');
  });

  it('the defaults tab shows the default branch with its link, the first month and the switch, without the tax pickers', async () => {
    const { puts } = api();
    open('/settings/defaults');
    const month = await screen.findByRole('combobox', { name: /^أول شهر في السنة المالية/ });
    expect(month).toHaveTextContent('كانون الثاني');
    expect(await screen.findByRole('link', { name: 'الفرع الرئيسي' })).toHaveAttribute('href', '/branches');
    // The tax pickers show from PK-06 on.
    expect(screen.queryByText(/ضريبة المبيعات الافتراضية/)).not.toBeInTheDocument();
    expect(screen.queryByText(/ضريبة المشتريات الافتراضية/)).not.toBeInTheDocument();

    await choose(month, 'نيسان');
    save();
    // The toast store outlives a test: an earlier test's "تم الحفظ" may still be closing.
    await waitFor(() => expect(puts()).toHaveLength(1));
    expect((await screen.findAllByText('تم الحفظ')).length).toBeGreaterThan(0);
    // Only this tab's keys: the tax keys are refused until PK-06 and the branch is S1-11's (decision 69).
    expect(puts()[0]?.body).toEqual({ settings: { fiscal_year_start_month: 4, require_two_factor: false } });
  });

  it('an owner without two-factor sees why require_two_factor is refused (decision 70)', async () => {
    const { state } = api({ twoFactor: false });
    open('/settings/defaults');
    fireEvent.click(await screen.findByRole('switch', { name: /إلزام التحقق الثنائي/ }));
    save();
    const field = (await screen.findByText('فعّل التحقق الثنائي لحسابك أولاً')).closest('[data-field]') as HTMLElement;
    expect(field).toHaveAttribute('data-field', 'settings.require_two_factor');
    expect(within(field).getByRole('link', { name: 'التحقق الثنائي' })).toHaveAttribute('href', '/account/two-factor');
    expect(state.answer.settings.require_two_factor).toBe(false);
    expect(screen.getByRole('alert')).toHaveTextContent('لم تُحفظ الإعدادات');
  });

  it('a read-only company sees the defaults locked and no "حفظ"', async () => {
    api({ who: 'read_only' });
    open('/settings/defaults');
    expect(await screen.findByRole('switch', { name: /إلزام التحقق الثنائي/ })).toBeDisabled();
    expect(screen.getByRole('combobox', { name: /^أول شهر في السنة المالية/ })).toBeDisabled();
    expect(screen.queryByRole('button', { name: 'حفظ' })).not.toBeInTheDocument();
  });

  it('every tab ends with the link to the next step of F2, the chart of accounts', async () => {
    api();
    open('/settings/numbering');
    const next = await screen.findByRole('link', { name: 'الخطوة التالية: شجرة الحسابات' });
    expect(next).toHaveAttribute('href', '/accounts');
    // Radix opens a tab on the mouse press.
    fireEvent.mouseDown(screen.getByRole('tab', { name: 'الإعدادات الافتراضية' }), { button: 0 });
    expect(await screen.findByRole('switch', { name: /إلزام التحقق الثنائي/ })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'الخطوة التالية: شجرة الحسابات' })).toBeInTheDocument();
  });

  it('a tab chosen from the keyboard keeps the focus on the tab list', async () => {
    api();
    const router = open('/settings/company');
    await screen.findByLabelText(/اسم الشركة التجاري/);
    // An arrow key moves the focus to the next tab, which opens it (automatic activation): the
    // page of the new tab must give the focus back to its tab, or the next arrow key is lost.
    act(() => screen.getByRole('tab', { name: 'الترقيم' }).focus());
    await waitFor(() => expect(router.state.location.pathname).toBe('/settings/numbering'));
    await screen.findByRole('table', { name: 'ترقيم المستندات' });
    expect(screen.getByRole('tab', { name: 'الترقيم' })).toHaveFocus();
    act(() => screen.getByRole('tab', { name: 'الإعدادات الافتراضية' }).focus());
    await waitFor(() => expect(router.state.location.pathname).toBe('/settings/defaults'));
    await screen.findByRole('switch', { name: /إلزام التحقق الثنائي/ });
    expect(screen.getByRole('tab', { name: 'الإعدادات الافتراضية' })).toHaveFocus();
  });
});

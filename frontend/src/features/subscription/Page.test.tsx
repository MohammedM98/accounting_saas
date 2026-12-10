import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeAll, describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import type { Me } from '@/lib/permissions';
import { meAnswers, type MeAnswer } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S5-01 Subscription (docs/screens/S5.md, PK-10-P4-01), on the API of PK-10-P3-04 mocked as it answers
// (decision 108): `GET /api/v1/subscription` with `trial_days_left` for a trial only and `days_left` for
// a paid end only, the usage V-32 counts, the active plans by monthly price, the history newest first,
// the contact with `payment_instructions`; `POST /api/v1/subscription/renewal-request` `{sent: true}`,
// or 429 `too_many_attempts` after three a day. The server half of each example is
// backend/tests/Feature/Platform/SubscriptionPageTest.php. The last case is the shell's: a write refused
// with 423 once the subscription ends while a form is open.

beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});

type Plan = {
  id: number;
  code: string;
  name_ar: string;
  price_monthly: string;
  price_yearly: string;
  currency_code: string;
  max_users: number | null;
  max_branches: number | null;
  trial_days: number;
};

const STARTER: Plan = { id: 1, code: 'starter', name_ar: 'الأساسية', price_monthly: '20.0000', price_yearly: '200.0000', currency_code: 'USD', max_users: 5, max_branches: null, trial_days: 14 };
const GROWTH: Plan = { id: 2, code: 'growth', name_ar: 'النمو', price_monthly: '45.0000', price_yearly: '450.0000', currency_code: 'USD', max_users: 15, max_branches: 5, trial_days: 14 };

// A trial that ends at the company's midnight starting 14/12/2026 (Asia/Hebron, UTC+2): 13/12 is its last day, 3 days left on 10/12.
const TRIAL = {
  status: 'trial',
  billing_cycle: null,
  starts_at: '2026-11-29T22:00:00Z',
  trial_ends_at: '2026-12-13T22:00:00Z',
  current_period_ends_at: null,
  suspended_at: null,
  // The API's dates in the company's time zone (PK-10-FX-01): the screen shows them, never works them out.
  ends_on: '2026-12-13',
  suspended_on: null,
  trial_days_left: 3,
  days_left: null,
  plan: STARTER,
};

const EXPIRED = {
  ...TRIAL,
  status: 'expired',
  billing_cycle: 'monthly',
  starts_at: '2026-10-31T22:00:00Z',
  trial_ends_at: null,
  current_period_ends_at: '2026-11-30T22:00:00Z',
  ends_on: '2026-11-30',
  trial_days_left: null,
  days_left: 0,
};

const page = (current: object, usersCount = 2) => ({
  data: {
    current,
    usage: { users_count: usersCount, branches_count: 1 },
    plans: [STARTER, GROWTH],
    history: [
      {
        id: 7,
        status: 'trial',
        billing_cycle: null,
        starts_at: '2026-09-30T21:00:00Z',
        trial_ends_at: '2026-10-14T21:00:00Z',
        current_period_ends_at: null,
        ends_on: '2026-10-14',
        plan: { id: 1, name_ar: 'الأساسية' },
      },
    ],
    contact: { email: 'billing@example.test', phone: '+970599111222', payment_instructions: 'حوّل الرسوم إلى حساب المنصة في بنك فلسطين' },
  },
});

const meWith = (who: MeAnswer, subscription: Me['subscription'], readOnly: boolean): Me => ({ ...structuredClone(meAnswers[who].data), subscription, read_only: readOnly });

function api({ me = meWith('owner', { status: 'trial', trial_ends_at: TRIAL.trial_ends_at, current_period_ends_at: null, ends_on: '2026-12-13', suspended_on: null, trial_days_left: 3 }, false), current = TRIAL as object, usersCount = 2, limit = 3 } = {}) {
  const sent: Record<string, unknown>[] = [];
  const reads: string[] = [];
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json({ data: me })),
    http.get('*/api/v1/subscription', () => {
      reads.push('subscription');
      return HttpResponse.json(page(current, usersCount));
    }),
    http.post('*/api/v1/subscription/renewal-request', async ({ request }) => {
      sent.push((await request.json()) as Record<string, unknown>);
      if (sent.length > limit) {
        return HttpResponse.json({ message: 'محاولات كثيرة، أعد المحاولة لاحقاً', code: 'too_many_attempts' }, { status: 429, headers: { 'Retry-After': '72000' } });
      }
      return HttpResponse.json({ data: { sent: true } });
    }),
  );
  return { sent, reads };
}

function open(path = '/subscription') {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

const current = () => screen.findByRole('region', { name: 'الاشتراك الحالي' });

async function sendRequest(message = '') {
  const header = await screen.findByRole('heading', { level: 1, name: 'الاشتراك' });
  expect(header).toBeInTheDocument();
  const buttons = await screen.findAllByRole('button', { name: 'طلب تجديد أو تغيير الباقة' });
  fireEvent.click(buttons[0]!);
  const dialog = await screen.findByRole('dialog', { name: 'طلب تجديد أو تغيير الباقة' });
  // Focus starts on the plan (part 7).
  await waitFor(() => expect(within(dialog).getByRole('combobox', { name: /^الباقة المطلوبة/ })).toHaveFocus());
  const text = within(dialog).getByLabelText('رسالة');
  if (message) fireEvent.change(text, { target: { value: message } });
  // Ctrl+Enter in the message sends; Enter alone is a new line.
  fireEvent.keyDown(text, { key: 'Enter' });
  fireEvent.keyDown(text, { key: 'Enter', ctrlKey: true });
  return dialog;
}

describe('S5-01 Subscription', () => {
  it('Given a trial ending in 3 days, when the owner opens `/subscription`, then the panel reads "تنتهي التجربة في …" with 3 days left from `trial_days_left`', async () => {
    api();
    open();
    const panel = await current();
    expect(await within(panel).findByText('تنتهي التجربة في 13/12/2026')).toBeInTheDocument();
    expect(within(panel).getByText('بقيت 3 أيام')).toBeInTheDocument();
    expect(within(panel).getByText('الأساسية')).toBeInTheDocument();
    expect(within(panel).getByText('تجربة')).toBeInTheDocument();
    // The cycle is "—" during the trial; the start date in the company's days.
    expect(within(panel).getByText('30/11/2026')).toBeInTheDocument();

    // The plans with their prices as the API gives them, the current one marked; the history; the contact.
    const plans = screen.getByRole('table', { name: 'الباقات' });
    expect(within(plans).getByText('20.00')).toBeInTheDocument();
    expect(within(plans).getByText('450.00')).toBeInTheDocument();
    expect(within(plans).getByText('باقتك الحالية')).toBeInTheDocument();
    const history = screen.getByRole('table', { name: 'الاشتراكات السابقة' });
    expect(within(history).getByText('01/10/2026')).toBeInTheDocument();
    // The row's last covered day, as the API gives it.
    expect(within(history).getByText('14/10/2026')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'billing@example.test' })).toHaveAttribute('href', 'mailto:billing@example.test');
    expect(screen.getByText('حوّل الرسوم إلى حساب المنصة في بنك فلسطين')).toBeInTheDocument();

    // The shell's trial banner, from `GET /api/v1/me`, leads here for the owner.
    const banner = screen.getByRole('status', { name: 'تنتهي الفترة التجريبية بعد 3 أيام' });
    expect(within(banner).getByRole('link', { name: 'تجديد الاشتراك' })).toHaveAttribute('href', '/subscription');
  });

  it('Given an expired subscription, when the owner sends a renewal request, then it succeeds (V-33 exempts the route) and the toast shows', async () => {
    const { sent } = api({
      me: meWith('owner', { status: 'expired', trial_ends_at: null, current_period_ends_at: EXPIRED.current_period_ends_at, ends_on: '2026-11-30', suspended_on: null, trial_days_left: null }, true),
      current: EXPIRED,
    });
    open();
    const panel = await current();
    expect(await within(panel).findByText('انتهى الاشتراك في 30/11/2026')).toBeInTheDocument();
    expect(within(panel).getByText('منتهٍ')).toBeInTheDocument();
    // What still works, in words (V-33).
    expect(within(panel).getByText('الشركة للقراءة فقط: يمكن عرض البيانات وتصديرها وطلب التجديد، ولا يُحفظ أي تغيير حتى يُسجَّل الدفع')).toBeInTheDocument();

    const dialog = await sendRequest('نريد الباقة السنوية');
    expect(await screen.findByText('وصل طلبك، وسنتواصل معك لإتمام الدفع')).toBeInTheDocument();
    await waitFor(() => expect(dialog).not.toBeInTheDocument());
    // The current plan and its cycle by default.
    expect(sent).toEqual([{ plan_id: 1, billing_cycle: 'monthly', message: 'نريد الباقة السنوية' }]);
  });

  it('Given a plan of 5 users and 5 active users, when the page opens, then the users meter reads "5 من 5" with "وصلت إلى الحد"', async () => {
    api({ usersCount: 5 });
    open();
    const users = await screen.findByRole('meter', { name: 'المستخدمون النشطون' });
    expect(users).toHaveAttribute('aria-valuenow', '5');
    expect(users).toHaveAttribute('aria-valuemax', '5');
    const usage = screen.getByRole('region', { name: 'الاستخدام' });
    expect(within(usage).getByText('5 من 5')).toBeInTheDocument();
    expect(within(usage).getByText('وصلت إلى الحد')).toBeInTheDocument();
    // A plan with no branch limit: "بلا حد" and no bar.
    expect(within(usage).getByText('بلا حد')).toBeInTheDocument();
    expect(screen.queryByRole('meter', { name: 'الفروع النشطة' })).not.toBeInTheDocument();
  });

  it('Given a fourth request on the same day, when it is sent, then it is refused with `too_many_attempts`', async () => {
    const { sent } = api({ limit: 0 });
    open();
    const dialog = await sendRequest();
    expect(await within(dialog).findByText('أرسلت ثلاثة طلبات خلال يوم. يمكنك الطلب مرة أخرى بعد 20 ساعة، أو التواصل معنا مباشرة')).toBeInTheDocument();
    // The dialog stays, with what was chosen.
    expect(dialog).toBeInTheDocument();
    expect(sent).toHaveLength(1);
  });

  it('Given the accountant, when they open `/subscription`, then the 403 page shows', async () => {
    const { reads } = api({ me: meWith('accountant', null, false) });
    open();
    expect(await screen.findByRole('heading', { name: 'لا تملك صلاحية لفتح هذه الصفحة' })).toBeInTheDocument();
    expect(reads).toEqual([]);
  });

  it('Given a read-only company, a form route shows the subscription page of S1-14 and its renew link opens `/subscription`', async () => {
    api({
      me: meWith('owner', { status: 'expired', trial_ends_at: null, current_period_ends_at: EXPIRED.current_period_ends_at, ends_on: '2026-11-30', suspended_on: null, trial_days_left: null }, true),
      current: EXPIRED,
    });
    // From a list to a form, then on to the subscription: each route decides afresh.
    const router = open('/users');
    await screen.findByRole('heading', { level: 1, name: 'المستخدمون' });
    await act(() => router.navigate('/users/new'));
    expect(await screen.findByRole('heading', { level: 1, name: 'انتهى الاشتراك: الشركة للقراءة فقط' })).toBeInTheDocument();
    fireEvent.click(within(screen.getByRole('main')).getByRole('link', { name: 'تجديد الاشتراك' }));
    expect(await screen.findByRole('heading', { level: 1, name: 'الاشتراك' })).toBeInTheDocument();
    expect(router.state.location.pathname).toBe('/subscription');
  });

  it('Given a suspended subscription whose paid period runs on, when the owner opens `/subscription`, then the end is the day it was suspended', async () => {
    const SUSPENDED = { ...EXPIRED, status: 'suspended', current_period_ends_at: '2027-11-30T22:00:00Z', suspended_at: '2026-12-05T08:00:00Z', ends_on: '2027-11-30', suspended_on: '2026-12-05', days_left: 355 };
    api({
      me: meWith('owner', { status: 'suspended', trial_ends_at: null, current_period_ends_at: SUSPENDED.current_period_ends_at, ends_on: '2027-11-30', suspended_on: '2026-12-05', trial_days_left: null }, true),
      current: SUSPENDED,
    });
    open();
    const panel = await current();
    expect(await within(panel).findByText('أُوقف الاشتراك في 05/12/2026')).toBeInTheDocument();
  });

  it('Given a trial that ended before the hourly job marked it, when the owner opens `/subscription`, then the server\'s read-only word wins and the trial\'s end is shown', async () => {
    const LAPSED = { ...TRIAL, trial_days_left: 0 };
    api({ me: meWith('owner', { status: 'trial', trial_ends_at: TRIAL.trial_ends_at, current_period_ends_at: null, ends_on: '2026-12-13', suspended_on: null, trial_days_left: 0 }, true), current: LAPSED });
    open();
    const panel = await current();
    expect(await within(panel).findByText('انتهى الاشتراك في 13/12/2026')).toBeInTheDocument();
    expect(within(panel).getByText('الشركة للقراءة فقط: يمكن عرض البيانات وتصديرها وطلب التجديد، ولا يُحفظ أي تغيير حتى يُسجَّل الدفع')).toBeInTheDocument();
  });

  it('a 423 on a save shows the read-only message and keeps the form', async () => {
    // The subscription ended while the form was open: the shell still read it writable.
    let readOnly = false;
    server.use(
      http.get('*/api/v1/me', () => HttpResponse.json({ data: { ...meAnswers.owner.data, read_only: readOnly } })),
      http.get('*/api/v1/roles', () =>
        HttpResponse.json({
          data: (['owner', 'accountant', 'data_entry', 'viewer'] as const).map((key, i) => ({ id: i + 1, key, name_ar: key, is_system: true, abilities: [], users_count: 0 })),
        }),
      ),
      http.post('*/api/v1/users', () => {
        readOnly = true;
        return HttpResponse.json({ message: 'انتهى الاشتراك أو أُوقف: الشركة للقراءة فقط حتى التجديد', code: 'company_read_only' }, { status: 423 });
      }),
    );
    open('/users/new');
    const field = (label: string) => screen.findByLabelText(new RegExp(`^${label}`), { selector: 'input' });
    fireEvent.change(await field('الاسم'), { target: { value: 'رنا عيسى' } });
    fireEvent.change(await field('البريد الإلكتروني'), { target: { value: 'rana@example.test' } });
    fireEvent.change(await field('كلمة المرور'), { target: { value: 'Sunrise2026x' } });
    fireEvent.change(await field('تأكيد كلمة المرور'), { target: { value: 'Sunrise2026x' } });
    fireEvent.click(screen.getAllByRole('button', { name: 'حفظ' })[0]!);

    // The message at the top of the form, which keeps what was typed.
    expect(await screen.findByRole('alert')).toHaveTextContent('انتهى الاشتراك أو أُوقف: الشركة للقراءة فقط حتى التجديد');
    // The shell reads `GET /api/v1/me` again and shows the read-only banner.
    expect(await screen.findByRole('status', { name: 'انتهى الاشتراك أو أُوقف: الشركة للقراءة فقط حتى التجديد' })).toBeInTheDocument();
    expect(await field('الاسم')).toHaveValue('رنا عيسى');
    expect(await field('البريد الإلكتروني')).toHaveValue('rana@example.test');
  });
});

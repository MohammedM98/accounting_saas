import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import type { Me } from '@/lib/permissions';
import { meAnswers } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S1-07 My account, the two-factor tab (docs/screens/S1.md, PK-02-P4-05), on the API of PK-02-P3-04
// mocked as it answers: the start asks the current password (decision 55; a wrong one is 422
// `invalid_credentials` on `current_password`, counted, decision 54) and answers the QR code and the
// key; the confirm takes a six-digit code (422 `two_factor_invalid` on `code`) and answers eight
// recovery codes once; new codes ask the password; turning off asks it and is 403 `forbidden` when the
// company requires two-factor. `GET /api/v1/me` carries `two_factor_enabled_at` (decision 58). The
// server half of each example is backend/tests/Feature/Core/TwoFactorTest.php.

const PASSWORD = 'password';
const GOOD_CODE = '123456';
const CONFIRMED_AT = '2026-12-06T08:30:00.000000Z';
const INVALID = 'كلمة المرور الحالية غير صحيحة';
const WRONG_CODE = 'الرمز غير صحيح';
const QR = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10"/></svg>';
const KEY = 'JBSWY3DPEHPK3PXP';
const codes = (round: number) => Array.from({ length: 8 }, (_, i) => `R${round}A${i}-B${i}C${i}D`);
const owner = meAnswers.owner.data;

function api(me: Me = owner) {
  const state = { user: me.user, pending: false, round: 0 };
  const sent: { start: unknown[]; confirm: unknown[]; codes: unknown[]; off: unknown[] } = { start: [], confirm: [], codes: [], off: [] };
  const wrongPassword = () => HttpResponse.json({ message: INVALID, code: 'invalid_credentials', errors: { current_password: [INVALID] } }, { status: 422 });
  const password = async (request: Request) => ((await request.json()) as { current_password: string }).current_password;
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json({ data: { ...me, user: state.user } })),
    http.post('*/api/v1/me/two-factor', async ({ request }) => {
      const typed = await password(request);
      sent.start.push(typed);
      if (typed !== PASSWORD) return wrongPassword();
      if (state.user.two_factor_enabled) return HttpResponse.json({ message: 'مفعّل', code: 'state_conflict' }, { status: 409 });
      state.pending = true;
      return HttpResponse.json({ data: { qr_svg: QR, setup_key: KEY } });
    }),
    http.post('*/api/v1/me/two-factor/confirm', async ({ request }) => {
      const { code } = (await request.json()) as { code: string };
      sent.confirm.push(code);
      if (!state.pending || code !== GOOD_CODE) {
        return HttpResponse.json({ message: WRONG_CODE, code: 'two_factor_invalid', errors: { code: [WRONG_CODE] } }, { status: 422 });
      }
      state.pending = false;
      state.user = { ...state.user, two_factor_enabled: true, two_factor_enabled_at: CONFIRMED_AT };
      state.round += 1;
      return HttpResponse.json({ data: { recovery_codes: codes(state.round) } });
    }),
    http.post('*/api/v1/me/two-factor/recovery-codes', async ({ request }) => {
      const typed = await password(request);
      sent.codes.push(typed);
      if (typed !== PASSWORD) return wrongPassword();
      state.round += 1;
      return HttpResponse.json({ data: { recovery_codes: codes(state.round) } });
    }),
    http.delete('*/api/v1/me/two-factor', async ({ request }) => {
      const typed = await password(request);
      sent.off.push(typed);
      if (me.require_two_factor) return HttpResponse.json({ message: 'الشركة تفرض التحقق الثنائي', code: 'forbidden' }, { status: 403 });
      if (typed !== PASSWORD) return wrongPassword();
      state.user = { ...state.user, two_factor_enabled: false, two_factor_enabled_at: null };
      return HttpResponse.json({ data: { two_factor_enabled: false } });
    }),
  );
  return { state, sent };
}

function open(path = '/account/two-factor') {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

const field = (name: RegExp | string) => screen.getByLabelText(name, { selector: 'input' });
const type = (name: RegExp | string, value: string) => fireEvent.change(field(name), { target: { value } });
const click = (name: string) => fireEvent.click(screen.getByRole('button', { name }));

/** Turns two-factor on up to the code: the password, the start, the QR code and the key. */
async function start(password = PASSWORD) {
  expect(await screen.findByText('التحقق الثنائي غير مفعّل')).toBeInTheDocument();
  type(/^كلمة المرور الحالية/, password);
  click('تفعيل التحقق الثنائي');
}

async function confirm(code: string) {
  await screen.findByRole('img', { name: /رمز QR/ });
  type(/^رمز التحقق/, code);
  click('تأكيد');
}

describe('S1-07 My account, the two-factor tab', () => {
  it('a wrong code is refused and two-factor stays off', async () => {
    const { state, sent } = api();
    open();

    await start();
    expect(await screen.findByRole('img', { name: /رمز QR/ })).toHaveAttribute('src', expect.stringMatching(/^data:image\/svg\+xml/));
    expect(screen.getByText(KEY)).toHaveAttribute('dir', 'ltr');
    expect(field(/^رمز التحقق/)).toHaveAttribute('inputmode', 'numeric');

    await confirm('654321');
    expect(await screen.findByText(WRONG_CODE)).toBeInTheDocument();
    await waitFor(() => expect(field(/^رمز التحقق/)).toHaveFocus());
    expect(field(/^رمز التحقق/)).toHaveValue('');
    expect(sent.confirm).toEqual(['654321']);
    expect(state.user.two_factor_enabled_at).toBeNull();
    expect(screen.queryByText('رموز الاسترداد')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'إيقاف التحقق الثنائي' })).not.toBeInTheDocument();
  });

  it('recovery codes are not shown again after a reload', async () => {
    api();
    open();
    await start();
    // A pasted code with a space is one value (part 7).
    await confirm('123 456');

    const block = await screen.findByRole('group', { name: 'رموز الاسترداد' });
    for (const code of codes(1)) expect(within(block).getByText(code)).toBeInTheDocument();
    expect(within(block).getByRole('button', { name: 'نسخ' })).toBeInTheDocument();
    expect(within(block).getByRole('button', { name: 'تنزيل' })).toBeInTheDocument();
    expect(await screen.findByText('06/12/2026 10:30')).toBeInTheDocument();
    // Only a company that requires two-factor goes on to the home page from here.
    expect(screen.queryByRole('button', { name: 'متابعة' })).not.toBeInTheDocument();

    // The reload: a new page with nothing kept but the server's answer.
    cleanup();
    open();
    expect(await screen.findByRole('button', { name: 'إنشاء رموز استرداد جديدة' })).toBeInTheDocument();
    expect(screen.getByText('06/12/2026 10:30')).toBeInTheDocument();
    expect(screen.queryByRole('group', { name: 'رموز الاسترداد' })).not.toBeInTheDocument();
    for (const code of codes(1)) expect(screen.queryByText(code)).not.toBeInTheDocument();
  });

  it('a wrong current password on turning on is shown beside it and starts nothing', async () => {
    const { sent } = api();
    open();
    await start('wrong');

    expect(await screen.findByText(INVALID)).toBeInTheDocument();
    expect(sent.start).toEqual(['wrong']);
    await waitFor(() => expect(field(/^كلمة المرور الحالية/)).toHaveFocus());
    expect(field(/^كلمة المرور الحالية/)).toHaveValue('');
    expect(screen.queryByRole('img', { name: /رمز QR/ })).not.toBeInTheDocument();
  });

  it('"إلغاء" during the setup goes back to the start, with nothing turned on', async () => {
    const { sent } = api();
    open();
    await start();
    await screen.findByRole('img', { name: /رمز QR/ });
    click('إلغاء');

    expect(await screen.findByText('التحقق الثنائي غير مفعّل')).toBeInTheDocument();
    expect(sent.confirm).toEqual([]);
  });

  it('asks the current password before turning on, and six digits before confirming', async () => {
    const { sent } = api();
    open();
    expect(await screen.findByText('التحقق الثنائي غير مفعّل')).toBeInTheDocument();
    click('تفعيل التحقق الثنائي');
    expect(await screen.findByText('أدخل كلمة المرور الحالية')).toBeInTheDocument();
    expect(sent.start).toEqual([]);

    type(/^كلمة المرور الحالية/, PASSWORD);
    click('تفعيل التحقق الثنائي');
    await confirm('12');
    expect(await screen.findByText('الرمز 6 أرقام')).toBeInTheDocument();
    expect(sent.confirm).toEqual([]);
  });

  it('new recovery codes replace the old ones and show once', async () => {
    const enabled: Me = { ...owner, user: { ...owner.user, two_factor_enabled: true, two_factor_enabled_at: CONFIRMED_AT } };
    const { sent } = api(enabled);
    open();

    expect(await screen.findByText('06/12/2026 10:30')).toBeInTheDocument();
    type(/^كلمة المرور الحالية/, PASSWORD);
    click('إنشاء رموز استرداد جديدة');

    const block = await screen.findByRole('group', { name: 'رموز الاسترداد' });
    for (const code of codes(1)) expect(within(block).getByText(code)).toBeInTheDocument();
    expect(sent.codes).toEqual([PASSWORD]);
    expect(field(/^كلمة المرور الحالية/)).toHaveValue('');
  });

  it('turning off asks in a ConfirmDialog, then two-factor is off', async () => {
    const enabled: Me = { ...owner, user: { ...owner.user, two_factor_enabled: true, two_factor_enabled_at: CONFIRMED_AT } };
    const { state, sent } = api(enabled);
    open();

    await screen.findByText('06/12/2026 10:30');
    // Without the password, nothing opens.
    click('إيقاف التحقق الثنائي');
    expect(await screen.findByText('أدخل كلمة المرور الحالية')).toBeInTheDocument();
    expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();

    type(/^كلمة المرور الحالية/, PASSWORD);
    click('إيقاف التحقق الثنائي');
    const dialog = await screen.findByRole('alertdialog');
    expect(sent.off).toEqual([]);
    fireEvent.click(within(dialog).getByRole('button', { name: 'إيقاف التحقق الثنائي' }));

    expect(await screen.findByText('التحقق الثنائي غير مفعّل')).toBeInTheDocument();
    expect(sent.off).toEqual([PASSWORD]);
    expect(state.user.two_factor_enabled).toBe(false);
  });

  it('a wrong password on turning off closes the dialog and is shown beside the field', async () => {
    const enabled: Me = { ...owner, user: { ...owner.user, two_factor_enabled: true, two_factor_enabled_at: CONFIRMED_AT } };
    api(enabled);
    open();

    await screen.findByText('06/12/2026 10:30');
    type(/^كلمة المرور الحالية/, 'wrong');
    click('إيقاف التحقق الثنائي');
    const dialog = await screen.findByRole('alertdialog');
    fireEvent.click(within(dialog).getByRole('button', { name: 'إيقاف التحقق الثنائي' }));

    await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
    expect(screen.getByText(INVALID)).toBeInTheDocument();
    await waitFor(() => expect(field(/^كلمة المرور الحالية/)).toHaveFocus());
    expect(field(/^كلمة المرور الحالية/)).toHaveValue('');
    expect(screen.getByRole('button', { name: 'إنشاء رموز استرداد جديدة' })).toBeInTheDocument();
  });

  it('a company that requires two-factor hides turning it off', async () => {
    const required: Me = { ...owner, require_two_factor: true, user: { ...owner.user, two_factor_enabled: true, two_factor_enabled_at: CONFIRMED_AT } };
    api(required);
    open();

    expect(await screen.findByRole('button', { name: 'إنشاء رموز استرداد جديدة' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'إيقاف التحقق الثنائي' })).not.toBeInTheDocument();
  });

  it('a user the company requires to turn it on sees the codes, then goes on to the home page', async () => {
    api({ ...owner, require_two_factor: true });
    const router = open();
    await start();
    await confirm(GOOD_CODE);

    expect(await screen.findByRole('group', { name: 'رموز الاسترداد' })).toBeInTheDocument();
    expect(router.state.location.pathname).toBe('/account/two-factor');
    click('متابعة');
    await waitFor(() => expect(router.state.location.pathname).toBe('/'));
  });
});

import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { meAnswers } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S1-05 Two-factor challenge (docs/screens/S1.md, PK-02-P4-03) on the API of PK-02-P3-04, mocked here
// as it answers: 200 `{ signed_in: true }` for the right code of the pending user, or one of their
// recovery codes, each used once; 422 `two_factor_invalid` on the field sent; 401 without a pending
// sign-in or after 5 minutes; 429 `too_many_attempts` after five tries a minute (decision 49). The
// `login` audit row of the first example is PK-03's (SB-11); the server half of each example is
// backend/tests/Feature/Core/TwoFactorTest.php.

const CODE = '123456';
const RECOVERY = 'ab12c-de34f';
const INVALID = 'رمز التحقق غير صحيح';
const PENDING = { pending: true };

type Challenge = { code?: string; recovery_code?: string };

/** The API of PK-02-P3-04 for a browser whose session holds a pending sign-in until it is used. */
function api({ pending = true } = {}) {
  const sent: Challenge[] = [];
  const state = { pending, signedIn: false, tries: 0, recovery: new Set([RECOVERY]) };
  server.use(
    http.get('*/api/v1/me', () =>
      state.signedIn ? HttpResponse.json(meAnswers.owner) : HttpResponse.json({ message: 'سجّل الدخول للمتابعة', code: 'unauthenticated' }, { status: 401 }),
    ),
    http.post('*/api/v1/two-factor-challenge', async ({ request }) => {
      const body = (await request.json()) as Challenge;
      sent.push(body);
      if (++state.tries > 5) {
        return HttpResponse.json({ message: 'محاولات كثيرة', code: 'too_many_attempts' }, { status: 429, headers: { 'Retry-After': '45' } });
      }
      if (!state.pending) return HttpResponse.json({ message: 'سجّل الدخول للمتابعة', code: 'unauthenticated' }, { status: 401 });
      const field = body.recovery_code === undefined ? 'code' : 'recovery_code';
      const right = field === 'code' ? body.code === CODE : state.recovery.delete(body.recovery_code ?? '');
      if (!right) return HttpResponse.json({ message: INVALID, code: 'two_factor_invalid', errors: { [field]: [INVALID] } }, { status: 422 });
      state.pending = false;
      state.signedIn = true;
      return HttpResponse.json({ data: { signed_in: true } });
    }),
  );
  return { sent, state };
}

/** S1-05 as S1-01 opens it: with the pending sign-in in the history state. */
function open(path: string | { pathname: string; search?: string; state?: unknown } = { pathname: '/two-factor', state: PENDING }) {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  const view = render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return { router, view };
}

const code = () => screen.getByRole('textbox', { name: /^رمز التحقق/ });
const recovery = () => screen.getByRole('textbox', { name: /^رمز الاسترداد/ });

async function verify(value = CODE, field = code) {
  await screen.findByRole('heading', { name: 'رمز التحقق' });
  fireEvent.change(field(), { target: { value } });
  fireEvent.click(screen.getByRole('button', { name: 'تحقق' }));
}

async function useRecovery() {
  await screen.findByRole('heading', { name: 'رمز التحقق' });
  fireEvent.click(screen.getByRole('button', { name: 'استخدام رمز استرداد' }));
}

describe('S1-05 Two-factor challenge', () => {
  it('Given a correct code, when the user submits, then they reach their home page', async () => {
    const { sent } = api();
    const { router } = open();

    await verify();

    expect(await screen.findByRole('navigation', { name: 'القائمة الرئيسية' })).toBeInTheDocument();
    expect(router.state.location.pathname).not.toBe('/two-factor');
    expect(sent).toEqual([{ code: CODE }]);
  });

  it('Given a wrong code, when the user submits, then it is refused with two_factor_invalid and the field is cleared', async () => {
    const { sent } = api();
    const { router } = open();

    await verify('654321');

    await waitFor(() => expect(code()).toHaveAccessibleDescription(expect.stringContaining(INVALID)));
    expect(code()).toHaveAttribute('aria-invalid', 'true');
    expect(code()).toHaveValue('');
    await waitFor(() => expect(code()).toHaveFocus());
    expect(router.state.location.pathname).toBe('/two-factor');
    expect(sent).toEqual([{ code: '654321' }]);
  });

  it('Given five wrong codes in a minute, when a sixth is sent, then it is refused with too_many_attempts', async () => {
    const { sent } = api();
    open();

    for (let i = 0; i < 5; i++) {
      await verify('000000');
      await waitFor(() => expect(code()).toHaveAccessibleDescription(expect.stringContaining(INVALID)));
    }
    await verify(CODE);

    expect(await screen.findByRole('alert')).toHaveTextContent('محاولات كثيرة، حاول بعد دقيقة واحدة');
    expect(sent).toHaveLength(6);
    await waitFor(() => expect(code()).toHaveFocus());
  });

  it('Given no pending sign-in, when the user opens /two-factor, then they are sent to S1-01', async () => {
    const { sent } = api({ pending: false });
    const { router } = open('/two-factor');

    expect(await screen.findByRole('heading', { name: 'تسجيل الدخول' })).toBeInTheDocument();
    expect(router.state.location.pathname).toBe('/login');
    expect(sent).toEqual([]);
  });

  it('Given a recovery code already used, when it is sent again, then it is refused with two_factor_invalid', async () => {
    const first = api();
    const once = open();
    await useRecovery();
    await verify(RECOVERY, recovery);
    await screen.findByRole('navigation', { name: 'القائمة الرئيسية' });
    once.view.unmount();
    // A new sign-in of the same user, whose code list no longer holds the one used.
    first.state.pending = true;
    first.state.signedIn = false;
    open();

    await useRecovery();
    await verify(RECOVERY, recovery);

    await waitFor(() => expect(recovery()).toHaveAccessibleDescription(expect.stringContaining(INVALID)));
    expect(recovery()).toHaveValue('');
    expect(first.sent).toEqual([{ recovery_code: RECOVERY }, { recovery_code: RECOVERY }]);
  });

  it('has the code field as the screen file gives it, focused, and the link back to S1-01', async () => {
    api();
    open();

    await screen.findByRole('heading', { name: 'رمز التحقق' });
    expect(screen.getByText('أدخل الرمز من تطبيق المصادقة')).toBeInTheDocument();
    expect(code()).toHaveAttribute('dir', 'ltr');
    expect(code()).toHaveAttribute('inputmode', 'numeric');
    expect(code()).toHaveAttribute('autocomplete', 'one-time-code');
    expect(code()).toHaveFocus();
    expect(screen.getByRole('link', { name: 'العودة إلى تسجيل الدخول' })).toHaveAttribute('href', '/login');
  });

  it('keeps the page to return to on the link back to S1-01', async () => {
    api();
    open({ pathname: '/two-factor', search: `?return=${encodeURIComponent('/accounts')}`, state: PENDING });

    await screen.findByRole('heading', { name: 'رمز التحقق' });
    expect(screen.getByRole('link', { name: 'العودة إلى تسجيل الدخول' })).toHaveAttribute('href', `/login?return=${encodeURIComponent('/accounts')}`);
  });

  it('accepts a pasted six-digit code with spaces as one value, and Enter submits', async () => {
    const { sent } = api();
    open();

    await screen.findByRole('heading', { name: 'رمز التحقق' });
    fireEvent.change(code(), { target: { value: ' 123 456 ' } });
    fireEvent.submit(code().closest('form') as HTMLFormElement);

    await screen.findByRole('navigation', { name: 'القائمة الرئيسية' });
    expect(sent).toEqual([{ code: CODE }]);
  });

  it('reads a code typed in Arabic-Indic digits', async () => {
    const { sent } = api();
    open();

    await verify('١٢٣٤٥٦');

    await screen.findByRole('navigation', { name: 'القائمة الرئيسية' });
    expect(sent).toEqual([{ code: CODE }]);
  });

  it('keeps the 429 message at the top when the user swaps to a recovery code', async () => {
    api();
    server.use(
      http.post('*/api/v1/two-factor-challenge', () =>
        HttpResponse.json({ message: 'محاولات كثيرة', code: 'too_many_attempts' }, { status: 429, headers: { 'Retry-After': '45' } }),
      ),
    );
    open();

    await verify();
    expect(await screen.findByRole('alert')).toHaveTextContent('محاولات كثيرة، حاول بعد دقيقة واحدة');
    fireEvent.click(screen.getByRole('button', { name: 'استخدام رمز استرداد' }));

    await waitFor(() => expect(recovery()).toHaveFocus());
    expect(screen.getByRole('alert')).toHaveTextContent('محاولات كثيرة، حاول بعد دقيقة واحدة');
  });

  it('sends a user who is already signed in on to the page to return to', async () => {
    const { state, sent } = api();
    state.signedIn = true;
    const { router } = open({ pathname: '/two-factor', search: `?return=${encodeURIComponent('/accounts')}`, state: PENDING });

    await waitFor(() => expect(router.state.location.pathname).toBe('/accounts'));
    expect(sent).toEqual([]);
  });

  it('never takes a public page as the page to return to', async () => {
    api();
    const { router } = open(`/two-factor?return=${encodeURIComponent('/two-factor')}`);

    expect(await screen.findByRole('heading', { name: 'تسجيل الدخول' })).toBeInTheDocument();
    expect(router.state.location.pathname + router.state.location.search).toBe('/login');
  });

  it('checks the code is six digits before sending', async () => {
    const { sent } = api();
    open();

    await verify('12345');
    await waitFor(() => expect(code()).toHaveAccessibleDescription(expect.stringContaining('الرمز 6 أرقام')));
    await verify('');
    await waitFor(() => expect(code()).toHaveAccessibleDescription(expect.stringContaining('أدخل رمز التحقق')));
    expect(sent).toEqual([]);
  });

  it('swaps the code field for the recovery-code field and back', async () => {
    const { sent } = api();
    open();

    await useRecovery();
    expect(screen.queryByRole('textbox', { name: /^رمز التحقق/ })).not.toBeInTheDocument();
    expect(recovery()).toHaveAttribute('dir', 'ltr');
    await waitFor(() => expect(recovery()).toHaveFocus());

    await verify('', recovery);
    await waitFor(() => expect(recovery()).toHaveAccessibleDescription('أدخل رمز الاسترداد'));

    fireEvent.click(screen.getByRole('button', { name: 'استخدام رمز التطبيق' }));
    await waitFor(() => expect(code()).toHaveFocus());
    expect(code()).not.toHaveAttribute('aria-invalid', 'true');
    expect(sent).toEqual([]);
  });

  it('goes back to S1-01 with a notice when the pending sign-in has expired, keeping the page to return to', async () => {
    const { state } = api();
    const { router } = open({ pathname: '/two-factor', search: `?return=${encodeURIComponent('/accounts')}`, state: PENDING });
    state.pending = false;

    await verify();

    expect(await screen.findByRole('heading', { name: 'تسجيل الدخول' })).toBeInTheDocument();
    expect(router.state.location.pathname + router.state.location.search).toBe(`/login?return=${encodeURIComponent('/accounts')}`);
    expect(screen.getByRole('status')).toHaveTextContent('انتهت مهلة التحقق، سجّل الدخول من جديد');
  });

  it('goes on to the page to return to after the code', async () => {
    api();
    const { router } = open({ pathname: '/two-factor', search: `?return=${encodeURIComponent('/accounts')}`, state: PENDING });

    await verify();

    await waitFor(() => expect(router.state.location.pathname).toBe('/accounts'));
  });

  it('shows account_locked at the top with the minutes left', async () => {
    api();
    server.use(
      http.post('*/api/v1/two-factor-challenge', () =>
        HttpResponse.json({ message: 'الحساب موقوف مؤقتاً', code: 'account_locked' }, { status: 429, headers: { 'Retry-After': '840' } }),
      ),
    );
    open();

    await verify('000000');

    expect(await screen.findByRole('alert')).toHaveTextContent('تم إيقاف الدخول مؤقتاً بعد محاولات فاشلة، حاول بعد 14 دقيقة');
  });

  it('shows the offline message inside the card when the network fails', async () => {
    api();
    server.use(http.post('*/api/v1/two-factor-challenge', () => HttpResponse.error()));
    open();

    await verify();

    expect(await screen.findByRole('alert')).toHaveTextContent('لا يوجد اتصال');
    await waitFor(() => expect(code()).toHaveFocus());
  });
});

import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { meAnswers } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S1-04 Reset password (docs/screens/S1.md, PK-02-P4-02) on the API of PK-02-P3-03, mocked here as it
// answers: 200 `{ reset: true }` for the right token of the email, single use and 60 minutes old at
// most, after which the user's sessions end; 422 `validation_failed` on `token` otherwise; 422
// `password_weak` on `password`; 429 after three tries in 15 minutes. That the reset ends the old
// session is the server's half of the first example, checked in
// backend/tests/Feature/Core/PasswordResetTest.php; here `/me` answers as that session would.

const EMAIL = 'sami@alamal.ps';
const TOKEN = 'a'.repeat(64);
const LINK = `/reset-password?token=${TOKEN}&email=${encodeURIComponent(EMAIL)}`;
const STRONG = 'Jericho2026x';
const NOTICE = 'تم تغيير كلمة المرور، سجّل الدخول';
const BAD_LINK = 'رابط تعيين كلمة المرور غير صالح أو منتهي أو استُعمل من قبل، فاطلب رابطاً جديداً';

type Reset = { token: string; email: string; password: string; password_confirmation: string };

/**
 * The API of PK-02-P3-03. `tokens` maps an email to its pending token and the token's age in minutes;
 * `signedIn` is the session of a browser that was signed in as the user before the reset.
 */
function api(age = 5) {
  const sent: Reset[] = [];
  const tokens = new Map([[EMAIL, { token: TOKEN, age }]]);
  const state = { signedIn: true, tries: 0 };
  server.use(
    http.get('*/api/v1/me', () =>
      state.signedIn ? HttpResponse.json(meAnswers.owner) : HttpResponse.json({ message: 'سجّل الدخول للمتابعة', code: 'unauthenticated' }, { status: 401 }),
    ),
    http.post('*/api/v1/reset-password', async ({ request }) => {
      const body = (await request.json()) as Reset;
      sent.push(body);
      if (++state.tries > 3) {
        return HttpResponse.json({ message: 'محاولات كثيرة', code: 'too_many_attempts' }, { status: 429, headers: { 'Retry-After': '600' } });
      }
      if (body.password === 'Password123') {
        return HttpResponse.json(
          { message: 'كلمة المرور 10 أحرف على الأقل وفيها حروف وأرقام', code: 'password_weak', errors: { password: ['كلمة المرور 10 أحرف على الأقل وفيها حروف وأرقام'] } },
          { status: 422 },
        );
      }
      const row = tokens.get(body.email);
      if (!row || row.token !== body.token || row.age >= 60) {
        return HttpResponse.json({ message: 'راجع الحقول المظللة', code: 'validation_failed', errors: { token: [BAD_LINK] } }, { status: 422 });
      }
      tokens.delete(body.email);
      state.signedIn = false;
      return HttpResponse.json({ data: { reset: true } });
    }),
  );
  return { sent, state };
}

function open(path: string | { pathname: string; state: unknown } = LINK) {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  const view = render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return { router, view };
}

const password = () => screen.getByLabelText(/^كلمة المرور الجديدة/);
const confirmation = () => screen.getByLabelText(/^تأكيد كلمة المرور/);

async function save(value = STRONG, again = value) {
  await screen.findByRole('heading', { name: 'تعيين كلمة مرور جديدة' });
  fireEvent.change(password(), { target: { value } });
  fireEvent.change(confirmation(), { target: { value: again } });
  fireEvent.click(screen.getByRole('button', { name: 'حفظ كلمة المرور' }));
}

describe('S1-04 Reset password', () => {
  it('Given a valid link, when the user saves a strong password, then they reach S1-01 with the notice, and a browser that was signed in as them gets 401 on its next call', async () => {
    const { sent } = api();
    const { router } = open();

    await save();

    expect(await screen.findByRole('heading', { name: 'تسجيل الدخول' })).toBeInTheDocument();
    expect(router.state.location.pathname).toBe('/login');
    expect(screen.getByRole('status')).toHaveTextContent(NOTICE);
    expect(sent).toEqual([{ token: TOKEN, email: EMAIL, password: STRONG, password_confirmation: STRONG }]);
    // The session from before the reset is gone: its next call is 401, and S1-01 stays.
    expect((await fetch(new URL('/api/v1/me', window.location.origin))).status).toBe(401);
    await waitFor(() => expect(router.state.location.state).toBeNull());
    expect(router.state.location.pathname).toBe('/login');
    expect(screen.getByRole('status')).toHaveTextContent(NOTICE);
  });

  it('Given a link older than 60 minutes, when the user saves, then it is refused with validation_failed on token and the link to S1-03 shows', async () => {
    api(61);
    open();

    await save();

    expect(await screen.findByRole('alert')).toHaveTextContent(BAD_LINK);
    const again = screen.getByRole('link', { name: 'طلب رابط جديد' });
    expect(again).toHaveAttribute('href', '/forgot-password');
    // A dead link takes the form away, so no further try of the limiter is spent on it (decision 52).
    expect(screen.queryByLabelText(/^كلمة المرور الجديدة/)).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'حفظ كلمة المرور' })).not.toBeInTheDocument();
    await waitFor(() => expect(again).toHaveFocus());
  });

  it('Given a link already used once, when it is used again, then it is refused the same way', async () => {
    api();
    const first = open();
    await save();
    await screen.findByRole('heading', { name: 'تسجيل الدخول' });
    first.view.unmount();
    open();

    await save('Nablus2026y');

    expect(await screen.findByRole('alert')).toHaveTextContent(BAD_LINK);
    expect(screen.getByRole('link', { name: 'طلب رابط جديد' })).toHaveAttribute('href', '/forgot-password');
  });

  it('a link without token shows the error block', async () => {
    const { sent } = api();
    open(`/reset-password?email=${encodeURIComponent(EMAIL)}`);

    expect(await screen.findByRole('alert')).toHaveTextContent('الرابط غير صالح');
    expect(screen.getByRole('link', { name: 'طلب رابط جديد' })).toHaveAttribute('href', '/forgot-password');
    expect(screen.queryByLabelText(/^كلمة المرور الجديدة/)).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'حفظ كلمة المرور' })).not.toBeInTheDocument();
    expect(sent).toEqual([]);
  });

  it('a link without email shows the error block too, and its token leaves the address', async () => {
    api();
    const { router } = open(`/reset-password?token=${TOKEN}`);

    expect(await screen.findByRole('alert')).toHaveTextContent('الرابط غير صالح');
    expect(screen.queryByLabelText(/^كلمة المرور الجديدة/)).not.toBeInTheDocument();
    await waitFor(() => expect(router.state.location.search).toBe(''));
    expect(router.state.location.state).toBeNull();
  });

  it('finds the link in the history state after a reload', async () => {
    const { sent } = api();
    open({ pathname: '/reset-password', state: { token: TOKEN, email: EMAIL } });

    await save();

    expect(await screen.findByRole('heading', { name: 'تسجيل الدخول' })).toBeInTheDocument();
    expect(sent).toEqual([{ token: TOKEN, email: EMAIL, password: STRONG, password_confirmation: STRONG }]);
  });

  it('shows the email of the link, focuses the new password, and takes the link out of the address', async () => {
    api();
    const { router } = open();

    await screen.findByRole('heading', { name: 'تعيين كلمة مرور جديدة' });
    expect(screen.getByText(EMAIL)).toHaveAttribute('dir', 'ltr');
    expect(screen.getByText(EMAIL).parentElement).toHaveTextContent(`للحساب ${EMAIL}`);
    // The account the new password is for, for a password manager.
    expect(document.querySelector('input[autocomplete="username"]')).toHaveValue(EMAIL);
    expect(password()).toHaveFocus();
    expect(password()).toHaveAttribute('type', 'password');
    expect(password()).toHaveAttribute('autocomplete', 'new-password');
    expect(confirmation()).toHaveAttribute('autocomplete', 'new-password');
    expect(password()).toHaveAccessibleDescription('10 أحرف على الأقل، فيها حروف وأرقام');
    // No link to S1-03 while the link may still be good (part 1, item 4).
    expect(screen.queryByRole('link', { name: 'طلب رابط جديد' })).not.toBeInTheDocument();
    // The token leaves the address bar and the history list, so it is not sent on as a Referer to the
    // server's logs; the history state keeps it for a reload.
    await waitFor(() => expect(router.state.location.search).toBe(''));
    expect(router.state.location.pathname).toBe('/reset-password');
    expect(screen.getByText(EMAIL)).toBeInTheDocument();
  });

  it('checks the confirmation and the password rule before sending, so no try of the limiter is spent', async () => {
    const { sent } = api();
    open();

    await save(STRONG, 'Jericho2026z');
    await waitFor(() => expect(confirmation()).toHaveAccessibleDescription('كلمتا المرور غير متطابقتين'));

    for (const weak of ['short1a', 'onlyletterspassword', '12345678901', `${'a1'.repeat(36)}b`]) {
      fireEvent.change(password(), { target: { value: weak } });
      fireEvent.change(confirmation(), { target: { value: weak } });
      fireEvent.click(screen.getByRole('button', { name: 'حفظ كلمة المرور' }));
      await waitFor(() => expect(password()).toHaveAttribute('aria-invalid', 'true'));
    }
    expect(password()).toHaveAccessibleDescription(/الحد 72/);
    expect(sent).toEqual([]);

    // Arabic letters count as letters, as on the server.
    await save('كلمةسرطويلة1');
    expect(await screen.findByRole('heading', { name: 'تسجيل الدخول' })).toBeInTheDocument();
  });

  it('asks for both passwords before sending anything', async () => {
    const { sent } = api();
    open();

    await save('', '');

    await waitFor(() => expect(password()).toHaveAccessibleDescription(/أدخل كلمة المرور الجديدة/));
    expect(confirmation()).toHaveAccessibleDescription('أعد كتابة كلمة المرور');
    expect(sent).toEqual([]);
  });

  it('shows the server password_weak beside the password', async () => {
    api();
    open();

    await save('Password123');

    await waitFor(() => expect(password()).toHaveAccessibleDescription(/كلمة المرور 10 أحرف على الأقل وفيها حروف وأرقام/));
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    expect(password()).toHaveValue('');
    await waitFor(() => expect(password()).toHaveFocus());
  });

  it('shows too_many_attempts at the top with the minutes', async () => {
    const { state } = api(61);
    state.tries = 3;
    open();

    await save();

    expect(await screen.findByRole('alert')).toHaveTextContent('محاولات كثيرة، حاول بعد 10 دقائق');
    expect(screen.queryByRole('link', { name: 'طلب رابط جديد' })).not.toBeInTheDocument();
    await waitFor(() => expect(password()).toHaveFocus());
  });

  it('saves with Enter in the confirmation', async () => {
    const { sent } = api();
    open();

    await screen.findByRole('heading', { name: 'تعيين كلمة مرور جديدة' });
    fireEvent.change(password(), { target: { value: STRONG } });
    fireEvent.change(confirmation(), { target: { value: STRONG } });
    fireEvent.submit(confirmation().closest('form') as HTMLFormElement);

    expect(await screen.findByText(NOTICE)).toBeInTheDocument();
    expect(sent).toHaveLength(1);
  });

  it('shows a network failure at the top and keeps the form', async () => {
    server.use(
      http.get('*/api/v1/me', () => HttpResponse.json({ code: 'unauthenticated' }, { status: 401 })),
      http.post('*/api/v1/reset-password', () => HttpResponse.error()),
    );
    open();

    await save();

    expect(await screen.findByRole('alert')).toHaveTextContent('لا يوجد اتصال بالإنترنت');
    expect(screen.getByRole('button', { name: 'حفظ كلمة المرور' })).toBeInTheDocument();
    await waitFor(() => expect(password()).toHaveFocus());
  });
});

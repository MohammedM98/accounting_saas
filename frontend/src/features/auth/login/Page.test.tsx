import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { meAnswers } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S1-01 Login (docs/screens/S1.md, PK-01-P4-01) on the API of PK-01-P3-03 and P3-04, mocked here as it
// answers: a guest's `/me` is 401, `POST /login` signs in and the next `/me` answers the user. The
// audit-log parts of the acceptance examples are checked in PK-03 (SB-11).

type Login = { email: string; password: string; remember: boolean };

/** The API of a browser that is signed out until `POST /login` answers `answer`. */
function api(answer: (body: Login) => Response = () => HttpResponse.json({ data: { two_factor: false } })) {
  const sent: Login[] = [];
  let signedIn = false;
  server.use(
    http.get('*/api/v1/me', () =>
      signedIn ? HttpResponse.json(meAnswers.owner) : HttpResponse.json({ message: 'سجّل الدخول للمتابعة', code: 'unauthenticated' }, { status: 401 }),
    ),
    http.post('*/api/v1/login', async ({ request }) => {
      const body = (await request.json()) as Login;
      sent.push(body);
      const response = answer(body);
      if (response.status === 200) signedIn = !(body.email === 'two-factor@alamal.ps');
      return response;
    }),
  );
  return sent;
}

function open(path = '/login') {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

const email = () => screen.getByRole('textbox', { name: 'البريد الإلكتروني' });
// The label ends with the required mark; the show button's own label also names the password.
const password = () => screen.getByLabelText(/^كلمة المرور/);

function signIn(withEmail = 'sami@alamal.ps', withPassword = 'Alamal-2026') {
  fireEvent.change(email(), { target: { value: withEmail } });
  fireEvent.change(password(), { target: { value: withPassword } });
  fireEvent.click(screen.getByRole('button', { name: 'دخول' }));
}

const error = (status: number, code: string, message: string, headers: Record<string, string> = {}, errors?: Record<string, string[]>) =>
  HttpResponse.json({ message, code, ...(errors ? { errors } : {}) }, { status, headers });

describe('S1-01 Login', () => {
  it('Given a user without two-factor, when they sign in with the right email and password, then they reach their home page', async () => {
    const sent = api();
    const router = open();

    expect(await screen.findByRole('heading', { name: 'تسجيل الدخول' })).toBeInTheDocument();
    // Focus starts on the email (part 7).
    await waitFor(() => expect(email()).toHaveFocus());
    signIn();

    // The owner's home page is the dashboard (screens S1, point 12), inside the shell.
    await waitFor(() => expect(router.state.location.pathname).toBe('/dashboard'));
    expect(await screen.findByRole('navigation', { name: 'القائمة الرئيسية' })).toBeInTheDocument();
    expect(sent).toEqual([{ email: 'sami@alamal.ps', password: 'Alamal-2026', remember: false }]);
  });

  it('Given a user with two-factor on, when they sign in with the right password, then S1-05 opens', async () => {
    api();
    const router = open();

    await screen.findByRole('heading', { name: 'تسجيل الدخول' });
    server.use(http.post('*/api/v1/login', () => HttpResponse.json({ data: { two_factor: true } })));
    signIn('two-factor@alamal.ps');

    // S1-05 itself, with the pending sign-in in the history state; no page of the app opens.
    expect(await screen.findByRole('heading', { name: 'رمز التحقق' })).toBeInTheDocument();
    expect(router.state.location.pathname).toBe('/two-factor');
    expect(router.state.location.state).toEqual({ pending: true });
    expect(screen.queryByRole('navigation', { name: 'القائمة الرئيسية' })).not.toBeInTheDocument();
  });

  it('Given a wrong password, when the user signs in, then the form shows invalid_credentials beside the email, keeps the email and clears the password', async () => {
    api(() => error(422, 'invalid_credentials', 'البريد أو كلمة المرور غير صحيحة', {}, { email: ['البريد أو كلمة المرور غير صحيحة'] }));
    const router = open();

    await screen.findByRole('heading', { name: 'تسجيل الدخول' });
    signIn('sami@alamal.ps', 'wrong-password-1');

    await waitFor(() => expect(email()).toHaveAccessibleDescription('البريد أو كلمة المرور غير صحيحة'));
    expect(email()).toHaveAttribute('aria-invalid', 'true');
    expect(email()).toHaveValue('sami@alamal.ps');
    expect(password()).toHaveValue('');
    // Focus moves to the cleared password (part 7).
    await waitFor(() => expect(password()).toHaveFocus());
    expect(router.state.location.pathname).toBe('/login');
  });

  it('Given five failed tries in a row, when the user tries again with the right password two minutes later, then the sign-in is refused with account_locked until 15 minutes after the fifth failure', async () => {
    // Locked at 10:00:50 until 10:15:50; the right password at 10:03 waits 12 minutes 50 seconds.
    api(() => error(429, 'account_locked', 'تم إيقاف الدخول مؤقتاً بعد محاولات فاشلة، حاول بعد 15 دقيقة', { 'Retry-After': '770' }));
    open();

    await screen.findByRole('heading', { name: 'تسجيل الدخول' });
    signIn();

    // At the top, with the minutes left.
    const alert = await screen.findByRole('alert');
    expect(alert).toHaveTextContent('تم إيقاف الدخول مؤقتاً بعد محاولات فاشلة، حاول بعد 13 دقيقة');
    expect(email()).toHaveValue('sami@alamal.ps');
    // The form stays usable.
    expect(screen.getByRole('button', { name: 'دخول' })).toBeEnabled();
  });

  it('Given a company the platform owner suspended, when its user signs in, then the sign-in is refused with company_blocked and no session is made', async () => {
    api(() => error(403, 'company_blocked', 'حساب الشركة موقوف، تواصل مع الدعم'));
    const router = open();

    await screen.findByRole('heading', { name: 'تسجيل الدخول' });
    signIn();

    expect(await screen.findByRole('alert')).toHaveTextContent('حساب الشركة موقوف، تواصل مع الدعم');
    expect(router.state.location.pathname).toBe('/login');
  });

  it('Given an email link that expired or was changed, when a signed-out user opens it, then S1-01 opens with the notice that the link was not used', async () => {
    api();
    // The link redirects to /?verified=0 (decision 46); the shell's 401 brings the user here with it.
    open(`/login?return=${encodeURIComponent('/?verified=0')}`);

    const notice = await screen.findByRole('status');
    expect(notice).toHaveTextContent('لم يُستعمل رابط التأكيد: الرابط غير صالح أو انتهت مدته. إن لم يُؤكَّد بريدك بعد، سجّل الدخول واطلب رابطاً جديداً من الشريط أعلى الصفحة');
  });
});

describe('S1-01 Login, the rest of the screen file', () => {
  it('shows that the email was verified, and goes back to the path the user came from after sign-in', async () => {
    api();
    const router = open(`/login?return=${encodeURIComponent('/?verified=1')}`);

    expect(await screen.findByRole('status')).toHaveTextContent('تم تأكيد بريدك الإلكتروني، سجّل الدخول للمتابعة');
    signIn();

    // `/` keeps the query on its way home, so the shell can confirm it.
    await waitFor(() => expect(router.state.location.pathname + router.state.location.search).toBe('/dashboard?verified=1'));
  });

  it('says the session ended when a page sent the user here, and returns to that page', async () => {
    api();
    const router = open(`/login?return=${encodeURIComponent('/reports/trial-balance?filter[branch_id]=2')}`);

    expect(await screen.findByRole('status')).toHaveTextContent('انتهت الجلسة، سجّل الدخول من جديد');
    signIn();

    await waitFor(() => expect(router.state.location.pathname + router.state.location.search).toBe('/reports/trial-balance?filter[branch_id]=2'));
  });

  it.each(['//evil.example', 'https://evil.example/', '/\\evil.example', '/login'])('never returns to %s, only to a page of the app', async (target) => {
    api();
    const router = open(`/login?return=${encodeURIComponent(target)}`);

    await screen.findByRole('heading', { name: 'تسجيل الدخول' });
    signIn();

    await waitFor(() => expect(router.state.location.pathname).toBe('/dashboard'));
  });

  it('sends remember when it is ticked', async () => {
    const sent = api();
    open();

    await screen.findByRole('heading', { name: 'تسجيل الدخول' });
    fireEvent.click(screen.getByRole('checkbox', { name: 'تذكرني' }));
    signIn();

    await waitFor(() => expect(sent).toEqual([{ email: 'sami@alamal.ps', password: 'Alamal-2026', remember: true }]));
  });

  it('asks for both fields before sending anything', async () => {
    const sent = api();
    open();

    await screen.findByRole('heading', { name: 'تسجيل الدخول' });
    fireEvent.click(screen.getByRole('button', { name: 'دخول' }));

    await waitFor(() => expect(email()).toHaveAccessibleDescription('أدخل البريد الإلكتروني'));
    expect(password()).toHaveAccessibleDescription('أدخل كلمة المرور');
    expect(email()).toHaveFocus();
    expect(sent).toEqual([]);
  });

  it('shows the wait of too_many_attempts from Retry-After', async () => {
    api(() => error(429, 'too_many_attempts', 'محاولات كثيرة، حاول بعد قليل', { 'Retry-After': '42' }));
    open();

    await screen.findByRole('heading', { name: 'تسجيل الدخول' });
    signIn();

    expect(await screen.findByRole('alert')).toHaveTextContent('محاولات كثيرة، حاول بعد دقيقة واحدة');
  });

  it('is busy while signing in: the button says so and the fields are disabled', async () => {
    let release: () => void = () => {};
    api(() => HttpResponse.json({ data: { two_factor: false } }));
    server.use(
      http.post('*/api/v1/login', () => new Promise<Response>((resolve) => (release = () => resolve(HttpResponse.json({ message: 'x', code: 'company_blocked' }, { status: 403 }))))),
    );
    open();

    await screen.findByRole('heading', { name: 'تسجيل الدخول' });
    signIn();

    const busy = await screen.findByRole('button', { name: 'جارٍ الدخول' });
    expect(busy).toHaveAttribute('aria-busy', 'true');
    expect(email()).toBeDisabled();
    expect(password()).toBeDisabled();
    release();
    expect(await screen.findByRole('button', { name: 'دخول' })).toBeEnabled();
  });

  it('shows the offline message inside the card when the network fails', async () => {
    api(() => HttpResponse.error());
    open();

    await screen.findByRole('heading', { name: 'تسجيل الدخول' });
    signIn();

    const alert = await screen.findByRole('alert');
    expect(alert).toHaveTextContent('لا يوجد اتصال بالإنترنت');
    expect(alert).toHaveTextContent('تحقق من اتصالك ثم أعد المحاولة');
  });

  it('shows and hides the password', async () => {
    api();
    open();

    await screen.findByRole('heading', { name: 'تسجيل الدخول' });
    expect(password()).toHaveAttribute('type', 'password');
    fireEvent.click(screen.getByRole('button', { name: 'إظهار كلمة المرور' }));
    expect(password()).toHaveAttribute('type', 'text');
    fireEvent.click(screen.getByRole('button', { name: 'إخفاء كلمة المرور' }));
    expect(password()).toHaveAttribute('type', 'password');
  });

  it('names the password field by its label alone, not by the show button beside it', async () => {
    api();
    open();

    await screen.findByRole('heading', { name: 'تسجيل الدخول' });
    // One label only: a second one (the field's wrapper) would add the show button's name to it.
    expect((password() as HTMLInputElement).labels).toHaveLength(1);
    expect(password()).toHaveAccessibleName('كلمة المرور');
    expect(email()).toHaveAccessibleName('البريد الإلكتروني');
  });

  it('puts the cursor in the password field when its box is clicked, as the label did', async () => {
    api();
    open();

    await screen.findByRole('heading', { name: 'تسجيل الدخول' });
    fireEvent.click(password().parentElement as HTMLElement);
    expect(password()).toHaveFocus();
  });

  it('has the email and password fields as the screen file gives them, and the two links', async () => {
    api();
    open();

    await screen.findByRole('heading', { name: 'تسجيل الدخول' });
    expect(email()).toHaveAttribute('dir', 'ltr');
    expect(email()).toHaveAttribute('autocomplete', 'username');
    expect(email()).toHaveAttribute('type', 'email');
    expect(password()).toHaveAttribute('autocomplete', 'current-password');
    expect(password()).toHaveAttribute('dir', 'ltr');
    expect(screen.getByRole('link', { name: 'نسيت كلمة المرور؟' })).toHaveAttribute('href', '/forgot-password');
    expect(screen.getByRole('link', { name: 'إنشاء شركة جديدة' })).toHaveAttribute('href', '/register');
  });

  it('shows a 422 that names no field of the form at the top', async () => {
    api(() => error(422, 'validation_failed', 'راجع الحقول المظللة', {}, { remember: ['قيمة غير صالحة'] }));
    open();

    await screen.findByRole('heading', { name: 'تسجيل الدخول' });
    signIn();

    expect(await screen.findByRole('alert')).toHaveTextContent('راجع الحقول المظللة');
  });

  it('moves focus to the first field the server refused', async () => {
    api(() => error(422, 'validation_failed', 'راجع الحقول المظللة', {}, { email: ['صيغة البريد غير صحيحة'] }));
    open();

    await screen.findByRole('heading', { name: 'تسجيل الدخول' });
    signIn('not-an-email');

    await waitFor(() => expect(email()).toHaveAccessibleDescription('صيغة البريد غير صحيحة'));
    await waitFor(() => expect(email()).toHaveFocus());
  });

  it('keeps the page to return to through S1-05', async () => {
    api();
    const router = open(`/login?return=${encodeURIComponent('/accounts')}`);

    await screen.findByRole('heading', { name: 'تسجيل الدخول' });
    server.use(http.post('*/api/v1/login', () => HttpResponse.json({ data: { two_factor: true } })));
    signIn('two-factor@alamal.ps');

    await waitFor(() => expect(router.state.location.pathname + router.state.location.search).toBe(`/two-factor?return=${encodeURIComponent('/accounts')}`));
  });

  it('sends a user who is already signed in to the page to return to', async () => {
    server.use(http.get('*/api/v1/me', () => HttpResponse.json(meAnswers.owner)));
    const router = open(`/login?return=${encodeURIComponent('/accounts')}`);

    await waitFor(() => expect(router.state.location.pathname).toBe('/accounts'));
  });

  it('sends a user who is already signed in to their home page', async () => {
    server.use(http.get('*/api/v1/me', () => HttpResponse.json(meAnswers.data_entry)));
    const router = open();

    await waitFor(() => expect(router.state.location.pathname).toBe('/sales-invoices'));
  });

  it('a company user with no ability yet (PK-01) lands in the shell, where the user menu signs out', async () => {
    const me = structuredClone(meAnswers.owner);
    me.data.abilities = [];
    me.data.user.role = null;
    api();
    server.use(
      http.post('*/api/v1/login', () => {
        server.use(http.get('*/api/v1/me', () => HttpResponse.json(me)));
        return HttpResponse.json({ data: { two_factor: false } });
      }),
    );
    const router = open();

    await screen.findByRole('heading', { name: 'تسجيل الدخول' });
    signIn();

    await waitFor(() => expect(router.state.location.pathname).toBe('/account/profile'));
    expect(await screen.findByRole('button', { name: new RegExp(me.data.user.name) })).toBeInTheDocument();
  });
});

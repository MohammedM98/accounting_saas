import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { server } from '@/test/setup';

// S1-03 Forgot password (docs/screens/S1.md, PK-02-P4-01) on the API of PK-02-P3-03, mocked here as it
// answers: `{ sent: true }` for every well-formed email, known or not, and 429 after three requests for
// one email in 15 minutes. The token row and the email's 60-minute link are the server's half of the
// examples, checked in backend/tests/Feature/Core/PasswordResetTest.php.

const KNOWN = 'sami@alamal.ps';
const SENT = 'إن كان البريد مسجلاً فستصلك رسالة خلال دقائق';

type Sent = { email: string };

/** The API of PK-02-P3-03: `rows` holds the token rows written, `sent` every body the screen sent. */
function api() {
  const sent: Sent[] = [];
  const rows: string[] = [];
  const count = new Map<string, number>();
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json({ message: 'سجّل الدخول للمتابعة', code: 'unauthenticated' }, { status: 401 })),
    http.post('*/api/v1/forgot-password', async ({ request }) => {
      const body = (await request.json()) as Sent;
      sent.push(body);
      if (!body.email.includes('@')) {
        return HttpResponse.json(
          { message: 'راجع الحقول المظللة', code: 'validation_failed', errors: { email: ['صيغة البريد غير صحيحة'] } },
          { status: 422 },
        );
      }
      const tries = (count.get(body.email) ?? 0) + 1;
      count.set(body.email, tries);
      if (tries > 3) {
        return HttpResponse.json({ message: 'محاولات كثيرة', code: 'too_many_attempts' }, { status: 429, headers: { 'Retry-After': '840' } });
      }
      if (body.email === KNOWN) rows.push(body.email);
      return HttpResponse.json({ data: { sent: true } });
    }),
  );
  return { sent, rows };
}

function open(path = '/forgot-password', state?: unknown) {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [{ pathname: path, state }] });
  const view = render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return { router, view };
}

const email = () => screen.getByRole('textbox', { name: /^البريد الإلكتروني/ });

async function send(value: string) {
  await screen.findByRole('heading', { name: 'نسيت كلمة المرور' });
  fireEvent.change(email(), { target: { value } });
  fireEvent.click(screen.getByRole('button', { name: 'إرسال الرابط' }));
}

describe('S1-03 Forgot password', () => {
  it('Given an email no user has, when the user sends it, then the same success text shows and no password_reset_tokens row is written', async () => {
    const { sent, rows } = api();
    open();

    await send('nobody@alamal.ps');

    expect(await screen.findByRole('status')).toHaveTextContent(SENT);
    // The form left with the focused button: the text takes focus, so it is read out and Tab goes on.
    await waitFor(() => expect(screen.getByRole('status')).toHaveFocus());
    expect(sent).toEqual([{ email: 'nobody@alamal.ps' }]);
    expect(rows).toEqual([]);
    // The text replaces the form, and names nothing about the email (part 3).
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'إرسال الرابط' })).not.toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'العودة إلى تسجيل الدخول' })).toHaveAttribute('href', '/login');
  });

  it('Given a known email, when the user sends it, then a token row is written and the email holds a link valid for 60 minutes', async () => {
    const { sent, rows } = api();
    open();

    await send(KNOWN);

    // The screen shows exactly what it shows for an unknown email: the answer cannot tell them apart.
    expect(await screen.findByText(SENT)).toBeInTheDocument();
    expect(sent).toEqual([{ email: KNOWN }]);
    expect(rows).toEqual([KNOWN]);
  });

  it('Given three requests for one email in 15 minutes, when a fourth is sent, then it is refused with too_many_attempts', async () => {
    api();
    for (let i = 0; i < 3; i++) {
      const { view } = open();
      await send(KNOWN);
      await screen.findByText(SENT);
      view.unmount();
    }
    open();

    await send(KNOWN);

    expect(await screen.findByRole('alert')).toHaveTextContent('محاولات كثيرة، حاول بعد 14 دقيقة');
    expect(screen.queryByText(SENT)).not.toBeInTheDocument();
    // The typed email stays, for a later try, and takes focus back from the disabled button.
    expect(email()).toHaveValue(KNOWN);
    await waitFor(() => expect(email()).toHaveFocus());
  });

  it('carries over the email typed on S1-01', async () => {
    api();
    const { router } = open('/login');

    await screen.findByRole('heading', { name: 'تسجيل الدخول' });
    fireEvent.change(screen.getByRole('textbox', { name: /^البريد الإلكتروني/ }), { target: { value: KNOWN } });
    fireEvent.click(screen.getByRole('link', { name: 'نسيت كلمة المرور؟' }));

    await screen.findByRole('heading', { name: 'نسيت كلمة المرور' });
    expect(router.state.location.pathname).toBe('/forgot-password');
    // Carried in the history state, not the address: the email stays out of the URL and server logs.
    expect(router.state.location.search).toBe('');
    expect(email()).toHaveValue(KNOWN);
    // And it leaves the history entry once the field holds it.
    await waitFor(() => expect(router.state.location.state).toBeNull());
    expect(router.state.location.pathname).toBe('/forgot-password');
    expect(email()).toHaveValue(KNOWN);
  });

  it('opens with an empty email, focused, when no email was typed on S1-01', async () => {
    api();
    open();

    await screen.findByRole('heading', { name: 'نسيت كلمة المرور' });
    expect(screen.getByText('أدخل بريدك وسنرسل لك رابطاً لتعيين كلمة مرور جديدة')).toBeInTheDocument();
    expect(email()).toHaveValue('');
    expect(email()).toHaveFocus();
    expect(email()).toHaveAttribute('dir', 'ltr');
    expect(email()).toHaveAttribute('type', 'email');
    expect(email()).toHaveAttribute('autocomplete', 'username');
    expect(screen.getByRole('link', { name: 'العودة إلى تسجيل الدخول' })).toHaveAttribute('href', '/login');
  });

  it('shows a malformed email beside the field and keeps it, with focus on it', async () => {
    api();
    open();

    await send('not-an-email');

    await waitFor(() => expect(email()).toHaveAccessibleDescription('صيغة البريد غير صحيحة'));
    await waitFor(() => expect(email()).toHaveFocus());
    expect(email()).toHaveValue('not-an-email');
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
  });

  it('asks for the email before sending anything', async () => {
    const { sent } = api();
    open();

    await send('  ');

    await waitFor(() => expect(email()).toHaveAccessibleDescription('أدخل البريد الإلكتروني'));
    expect(sent).toEqual([]);
  });

  it('sends with Enter in the field and trims the email', async () => {
    const { sent } = api();
    open();

    await screen.findByRole('heading', { name: 'نسيت كلمة المرور' });
    fireEvent.change(email(), { target: { value: `  ${KNOWN} ` } });
    fireEvent.submit(email().closest('form') as HTMLFormElement);

    expect(await screen.findByText(SENT)).toBeInTheDocument();
    expect(sent).toEqual([{ email: KNOWN }]);
  });

  it('shows a server failure at the top and keeps the form', async () => {
    server.use(
      http.get('*/api/v1/me', () => HttpResponse.json({ code: 'unauthenticated' }, { status: 401 })),
      http.post('*/api/v1/forgot-password', () => HttpResponse.error()),
    );
    open();

    await send(KNOWN);

    expect(await screen.findByRole('alert')).toHaveTextContent('لا يوجد اتصال بالإنترنت');
    expect(email()).toHaveValue(KNOWN);
    await waitFor(() => expect(email()).toHaveFocus());
  });
});

import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { navigation } from '@/lib/api';
import type { Me } from '@/lib/permissions';
import { meAnswers } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S1-07 My account, part 1 (docs/screens/S1.md, PK-02-P4-04): the page, its four tabs, the profile and
// the password tabs, on the API of PK-02-P3-05 mocked as it answers: `PUT /api/v1/me` takes the name and
// the phone and answers the user object; `PUT /api/v1/me/password` checks the current password (422
// `invalid_credentials` on `current_password`, counted; 429 `account_locked` after five) and ends every
// other session of the user. The server half of each example is backend/tests/Feature/Core/AccountTest.php.

const PASSWORD = 'password';
const NEW_PASSWORD = 'Samer-New-Pass-2026';
const INVALID = 'كلمة المرور الحالية غير صحيحة';
const owner = meAnswers.owner.data;
const withBranch: Me = { ...owner, user: { ...owner.user, branch_id: 7, branch: { id: 7, name: 'فرع رام الله' } } };

type Browser = 'A' | 'B';

/**
 * The API of PK-02-P3-05 for one user signed in on two browsers. The mock cannot read cookies, so the
 * test says which browser sends (`state.browser`); a password change ends every session but its own.
 */
function api(me: Me = withBranch) {
  const state = { browser: 'A' as Browser, live: new Set<Browser>(['A', 'B']), password: PASSWORD, user: me.user, tries: 0 };
  const sent: { profile: unknown[]; password: unknown[] } = { profile: [], password: [] };
  const signedOut = () => HttpResponse.json({ message: 'سجّل الدخول للمتابعة', code: 'unauthenticated' }, { status: 401 });
  server.use(
    http.get('*/api/v1/me', () => (state.live.has(state.browser) ? HttpResponse.json({ data: { ...me, user: state.user } }) : signedOut())),
    http.put('*/api/v1/me', async ({ request }) => {
      if (!state.live.has(state.browser)) return signedOut();
      const body = (await request.json()) as { name: string; phone: string | null };
      sent.profile.push(body);
      if (me.read_only) return HttpResponse.json({ message: 'انتهى الاشتراك', code: 'company_read_only' }, { status: 423 });
      if (body.name.length > 150) {
        return HttpResponse.json({ message: 'الاسم طويل', code: 'validation_failed', errors: { name: ['الاسم أطول من 150 حرفاً'] } }, { status: 422 });
      }
      state.user = { ...state.user, name: body.name, phone: body.phone };
      return HttpResponse.json({ data: state.user });
    }),
    http.put('*/api/v1/me/password', async ({ request }) => {
      if (!state.live.has(state.browser)) return signedOut();
      const body = (await request.json()) as { current_password: string; password: string; password_confirmation: string };
      sent.password.push(body);
      if (state.tries >= 5) {
        return HttpResponse.json({ message: 'الحساب موقوف مؤقتاً', code: 'account_locked' }, { status: 429, headers: { 'Retry-After': '840' } });
      }
      if (body.current_password !== state.password) {
        state.tries += 1;
        return HttpResponse.json({ message: INVALID, code: 'invalid_credentials', errors: { current_password: [INVALID] } }, { status: 422 });
      }
      state.tries = 0;
      state.password = body.password;
      state.live = new Set([state.browser]);
      return HttpResponse.json({ data: { changed: true } });
    }),
  );
  return { state, sent };
}

function open(path = '/account/profile') {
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

async function changePassword(current = PASSWORD, next = NEW_PASSWORD, confirmation = next) {
  await screen.findByRole('tab', { name: 'كلمة المرور', selected: true });
  type(/^كلمة المرور الحالية/, current);
  type(/^كلمة المرور الجديدة/, next);
  type(/^تأكيد كلمة المرور/, confirmation);
  fireEvent.click(screen.getByRole('button', { name: 'تغيير كلمة المرور' }));
}

afterEach(() => vi.restoreAllMocks());

describe('S1-07 My account, the page and the profile and password tabs', () => {
  it('changing the password in one browser ends the other', async () => {
    const go = vi.spyOn(navigation, 'go').mockImplementation(() => {});
    const { state } = api();

    // Browser A changes the password.
    open('/account/password');
    await changePassword();
    expect(await screen.findByText('تم تغيير كلمة المرور وإنهاء جلساتك الأخرى')).toBeInTheDocument();
    expect(field(/^كلمة المرور الحالية/)).toHaveValue('');
    expect(field(/^كلمة المرور الجديدة/)).toHaveValue('');
    expect(field(/^تأكيد كلمة المرور/)).toHaveValue('');
    await waitFor(() => expect(field(/^كلمة المرور الحالية/)).toHaveFocus());
    expect(go).not.toHaveBeenCalled();

    // Browser B's next call answers 401 and it goes to S1-01.
    state.browser = 'B';
    open('/account/profile');
    await waitFor(() => expect(go).toHaveBeenCalledWith(expect.stringMatching(/^\/login\?return=/)));
  });

  it('a wrong current password shows invalid_credentials beside it', async () => {
    const { sent } = api();
    open('/account/password');

    await changePassword('wrong-password');

    const current = field(/^كلمة المرور الحالية/);
    expect(await screen.findByText(INVALID)).toBeInTheDocument();
    expect(current).toHaveAttribute('aria-invalid', 'true');
    expect(current).toHaveAccessibleDescription(expect.stringContaining(INVALID));
    // The secret is cleared and takes focus; the new password stays.
    expect(current).toHaveValue('');
    await waitFor(() => expect(current).toHaveFocus());
    expect(field(/^كلمة المرور الجديدة/)).toHaveValue(NEW_PASSWORD);
    expect(screen.getByRole('alert')).toHaveTextContent('صحّح الحقول المعلَّمة');
    expect(sent.password).toHaveLength(1);
  });

  it('the email is read-only', async () => {
    const { sent } = api();
    open('/account/profile');

    // Shown as text beside its name, not as a field.
    const email = await screen.findByText(owner.user.email);
    expect(email.tagName).toBe('DD');
    expect(email).toHaveAttribute('dir', 'ltr');
    expect(screen.getByText('البريد الإلكتروني').tagName).toBe('DT');
    expect(screen.getByText('فرع رام الله').tagName).toBe('DD');
    expect(screen.queryByDisplayValue(owner.user.email)).not.toBeInTheDocument();
    expect(screen.getAllByRole('textbox').map((box) => box.getAttribute('name'))).toEqual(['name', 'phone']);

    type(/^الاسم/, 'سامر خليل الأحمد');
    fireEvent.click(screen.getByRole('button', { name: 'حفظ' }));

    // Only the name and the phone are sent (screens S1, point 8); the top bar shows the new name.
    await waitFor(() => expect(sent.profile).toEqual([{ name: 'سامر خليل الأحمد', phone: owner.user.phone }]));
    expect(await screen.findByText('حُفظ الملف الشخصي')).toBeInTheDocument();
    expect(await screen.findByRole('button', { name: /سامر خليل الأحمد/ })).toBeInTheDocument();
  });

  it('opens on the profile tab and moves between the four tabs by their routes', async () => {
    api();
    const router = open('/account');

    expect(await screen.findByRole('heading', { level: 1, name: 'حسابي' })).toBeInTheDocument();
    await waitFor(() => expect(router.state.location.pathname).toBe('/account/profile'));
    const tabs = screen.getByRole('tablist', { name: 'أقسام حسابي' });
    expect(within(tabs).getAllByRole('tab').map((tab) => tab.textContent)).toEqual(['الملف الشخصي', 'كلمة المرور', 'التحقق الثنائي', 'جلساتي']);
    expect(field(/^الاسم/)).toHaveValue(owner.user.name);
    expect(field(/^الهاتف/)).toHaveAttribute('dir', 'ltr');

    fireEvent.mouseDown(screen.getByRole('tab', { name: 'كلمة المرور' }));
    await waitFor(() => expect(router.state.location.pathname).toBe('/account/password'));
    expect(await screen.findByRole('button', { name: 'تغيير كلمة المرور' })).toBeInTheDocument();
    expect(field(/^كلمة المرور الحالية/)).toHaveAttribute('autocomplete', 'current-password');
    expect(field(/^كلمة المرور الجديدة/)).toHaveAttribute('autocomplete', 'new-password');
    expect(field(/^كلمة المرور الجديدة/)).toHaveAttribute('dir', 'ltr');

    // The two-factor and sessions tabs are tested in TwoFactorTab.test.tsx and SessionsTab.test.tsx.
    fireEvent.mouseDown(screen.getByRole('tab', { name: 'جلساتي' }));
    await waitFor(() => expect(router.state.location.pathname).toBe('/account/sessions'));
    expect(screen.queryByRole('button', { name: 'تغيير كلمة المرور' })).not.toBeInTheDocument();
  });

  it('a 422 on no field of the tab shows its message at the top, and one on the confirmation marks it', async () => {
    api();
    server.use(
      http.put('*/api/v1/me/password', () =>
        HttpResponse.json({ message: 'كلمتا المرور غير متطابقتين', code: 'validation_failed', errors: { password_confirmation: ['كلمتا المرور غير متطابقتين'] } }, { status: 422 }),
      ),
      http.put('*/api/v1/me', () => HttpResponse.json({ message: 'لم يُقبل الطلب', code: 'validation_failed', errors: {} }, { status: 422 })),
    );
    open('/account/password');

    await changePassword();
    const confirmation = field(/^تأكيد كلمة المرور/);
    await waitFor(() => expect(confirmation).toHaveAttribute('aria-invalid', 'true'));
    expect(field(/^كلمة المرور الجديدة/)).not.toHaveAttribute('aria-invalid');
    await waitFor(() => expect(confirmation).toHaveFocus());

    fireEvent.mouseDown(screen.getByRole('tab', { name: 'الملف الشخصي' }));
    fireEvent.click(await screen.findByRole('button', { name: 'حفظ' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('لم يُقبل الطلب');
  });

  it('an unknown tab opens the profile tab', async () => {
    api();
    const router = open('/account/other');
    await waitFor(() => expect(router.state.location.pathname).toBe('/account/profile'));
  });

  it('checks the new password and its confirmation before sending', async () => {
    const { sent } = api();
    open('/account/password');

    await changePassword(PASSWORD, 'short1', 'short1');
    expect(await screen.findByText('كلمة المرور أقصر من 10 أحرف أو تنقصها حروف أو أرقام')).toBeInTheDocument();

    await changePassword(PASSWORD, NEW_PASSWORD, 'Samer-New-Pass-2027');
    expect(await screen.findByText('كلمتا المرور غير متطابقتين')).toBeInTheDocument();

    await changePassword('', NEW_PASSWORD);
    expect(await screen.findByText('أدخل كلمة المرور الحالية')).toBeInTheDocument();
    expect(sent.password).toEqual([]);
  });

  it('five wrong current passwords lock: the message with the minutes is at the top', async () => {
    const { state } = api();
    state.tries = 5;
    open('/account/password');

    await changePassword();

    expect(await screen.findByRole('alert')).toHaveTextContent('حاول بعد 14 دقيقة');
  });

  it('a name the server refuses is shown beside it and keeps what was typed', async () => {
    api();
    open('/account/profile');
    const long = 'ا'.repeat(151);

    await screen.findByRole('tab', { name: 'الملف الشخصي', selected: true });
    type(/^الاسم/, long);
    fireEvent.click(screen.getByRole('button', { name: 'حفظ' }));

    expect(await screen.findByText('الاسم أطول من 150 حرفاً')).toBeInTheDocument();
    expect(field(/^الاسم/)).toHaveValue(long);
    await waitFor(() => expect(field(/^الاسم/)).toHaveFocus());
  });

  it('a read-only company hides the profile save and keeps the password change (V-33, decision 3)', async () => {
    const { sent } = api({ ...meAnswers.read_only.data, user: withBranch.user });
    open('/account/profile');

    expect(await screen.findByLabelText(/^الاسم/)).toBeDisabled();
    expect(screen.queryByRole('button', { name: 'حفظ' })).not.toBeInTheDocument();
    fireEvent.submit(field(/^الاسم/));
    expect(sent.profile).toEqual([]);

    fireEvent.mouseDown(screen.getByRole('tab', { name: 'كلمة المرور' }));
    await changePassword();
    expect(await screen.findByText('تم تغيير كلمة المرور وإنهاء جلساتك الأخرى')).toBeInTheDocument();
  });

  it('the platform owner has no default branch to show', async () => {
    api(meAnswers.platform_owner.data);
    open('/account/profile');

    expect(await screen.findByText(meAnswers.platform_owner.data.user.email)).toBeInTheDocument();
    expect(screen.queryByText('الفرع الافتراضي')).not.toBeInTheDocument();
  });

  it('a company that requires two-factor shows only the two-factor tab', async () => {
    api({ ...owner, require_two_factor: true });
    const router = open('/account/two-factor');

    const tabs = await screen.findByRole('tablist', { name: 'أقسام حسابي' });
    expect(within(tabs).getAllByRole('tab').map((tab) => tab.textContent)).toEqual(['التحقق الثنائي']);
    expect(router.state.location.pathname).toBe('/account/two-factor');
  });
});

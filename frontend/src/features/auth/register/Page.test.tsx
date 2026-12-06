import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeAll, describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { meAnswers } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S1-02 Register company (docs/screens/S1.md, PK-01-P4-02) on the API of PK-01-P3-02, mocked here as it
// answers: a guest's `/me` is 401, `POST /register` answers 201 and signs the owner in, and the next
// `/me` answers the owner. The rows the registration writes (the default branch, the three currencies
// with the chosen base) are checked on the server by RegistrationTest; here, what the screen sends and
// shows. Until PK-03 builds S1-12, success goes home with the notice (PK-01-P4-02, "Does").

// jsdom has no pointer capture and no scrolling into view; Radix Select calls both.
beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});

type Register = {
  company: { name: string; legal_name: string; tax_number: string; base_currency_code: string };
  user: { name: string; email: string; phone: string; password: string; password_confirmation: string };
};

/** A PK-01 owner: no role and no ability yet, so home is the account page (PK-01, point 3). */
function owner() {
  const me = structuredClone(meAnswers.owner);
  me.data.abilities = [];
  me.data.user.role = null;
  return me;
}

/** The API of a browser that is signed out until `POST /register` answers `answer`. */
function api(answer: (body: Register) => Response = () => HttpResponse.json({ data: { tenant: { id: 7, name: 'شركة الأمل للتجارة' }, user: { id: 9, name: 'سامي الخطيب', email: 'sami@alamal.ps' } } }, { status: 201 })) {
  const sent: Register[] = [];
  let signedIn = false;
  server.use(
    http.get('*/api/v1/me', () =>
      signedIn ? HttpResponse.json(owner()) : HttpResponse.json({ message: 'سجّل الدخول للمتابعة', code: 'unauthenticated' }, { status: 401 }),
    ),
    http.post('*/api/v1/register', async ({ request }) => {
      const body = (await request.json()) as Register;
      sent.push(body);
      const response = answer(body);
      if (response.status === 201) signedIn = true;
      return response;
    }),
  );
  return sent;
}

function open(path = '/register') {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

// Each label ends with the required mark where there is one.
const field = (label: string) => screen.getByLabelText(new RegExp(`^${label}`));
const companyName = () => field('اسم الشركة التجاري');
const email = () => field('البريد الإلكتروني');
const password = () => field('كلمة المرور');
const confirmation = () => field('تأكيد كلمة المرور');
const currency = () => screen.getByRole('combobox', { name: /^عملة الأساس/ });

const company = {
  name: 'شركة الأمل للتجارة',
  legal_name: 'شركة الأمل للتجارة العامة م.خ.م',
  tax_number: '562837491',
  base_currency_code: 'ILS',
};
const user = {
  name: 'سامي الخطيب',
  email: 'sami@alamal.ps',
  phone: '+970 599 123 456',
  password: 'Alamal-2026',
  password_confirmation: 'Alamal-2026',
};

function fill(withUser: Partial<typeof user> = {}) {
  const values = { ...user, ...withUser };
  fireEvent.change(companyName(), { target: { value: company.name } });
  fireEvent.change(field('الاسم القانوني'), { target: { value: company.legal_name } });
  fireEvent.change(field('الرقم الضريبي'), { target: { value: company.tax_number } });
  fireEvent.change(field('اسم المالك'), { target: { value: values.name } });
  fireEvent.change(email(), { target: { value: values.email } });
  fireEvent.change(field('الهاتف'), { target: { value: values.phone } });
  fireEvent.change(password(), { target: { value: values.password } });
  fireEvent.change(confirmation(), { target: { value: values.password_confirmation } });
}

const create = () => fireEvent.click(screen.getByRole('button', { name: 'إنشاء الشركة' }));

const refused = (code: string, message: string, errors: Record<string, string[]>) =>
  HttpResponse.json({ message, code, errors }, { status: 422 });

describe('S1-02 Register company', () => {
  it('Given a new email, when the form is sent, then the answer is 201, the user is signed in as owner, S1-12 opens, and the company has a default branch and the currencies ILS (base), USD and JOD', async () => {
    const sent = api();
    const router = open();

    expect(await screen.findByRole('heading', { level: 1, name: 'تسجيل شركة جديدة' })).toBeInTheDocument();
    // Empty state: the empty form, focus on the company name (part 4).
    await waitFor(() => expect(companyName()).toHaveFocus());
    expect(currency()).toHaveTextContent('ILS');
    fill();
    create();

    // Signed in as the owner: the shell's home for a user with no ability yet, with the notice.
    await waitFor(() => expect(router.state.location.pathname).toBe('/account/profile'));
    expect(await screen.findByText('تم إنشاء الشركة')).toBeInTheDocument();
    expect(await screen.findByRole('button', { name: new RegExp(owner().data.user.name) })).toBeInTheDocument();
    expect(sent).toEqual([{ company, user }]);
  });

  it('Given an email already used by a user of another company, when the form is sent, then it is refused with email_taken beside the email and no company is created', async () => {
    api(() => refused('email_taken', 'البريد الإلكتروني مستخدم', { 'user.email': ['البريد الإلكتروني مستخدم'] }));
    const router = open();

    await screen.findByRole('heading', { level: 1, name: 'تسجيل شركة جديدة' });
    fill();
    create();

    await waitFor(() => expect(email()).toHaveAccessibleDescription('البريد الإلكتروني مستخدم'));
    expect(email()).toHaveAttribute('aria-invalid', 'true');
    await waitFor(() => expect(email()).toHaveFocus());
    // The short summary at the top, not the field's own message a second time (S1 section 1.2).
    expect(screen.getByRole('alert')).toHaveTextContent('راجع الحقول المظللة');
    expect(screen.getByRole('alert')).not.toHaveTextContent('البريد الإلكتروني مستخدم');
    expect(router.state.location.pathname).toBe('/register');
  });

  it('Given the password abc123, when the form is sent, then it is refused with password_weak', async () => {
    const weak = 'كلمة المرور 10 أحرف على الأقل وفيها حروف وأرقام';
    const sent = api(() => refused('password_weak', weak, { 'user.password': [weak] }));
    open();

    await screen.findByRole('heading', { level: 1, name: 'تسجيل شركة جديدة' });
    fill({ password: 'abc123', password_confirmation: 'abc123' });
    create();

    // Under the hint, which stays.
    await waitFor(() => expect(password()).toHaveAccessibleDescription(`10 أحرف على الأقل، فيها حروف وأرقام ${weak}`));
    expect(password()).toHaveAttribute('aria-invalid', 'true');
    await waitFor(() => expect(password()).toHaveFocus());
    // The server judges the password (SB-07); the screen sent it as typed.
    expect(sent[0]?.user.password).toBe('abc123');
  });

  it('Given the base currency USD is chosen, when the company is created, then tenants.base_currency_code is USD and the USD currency row has is_base = 1', async () => {
    const sent = api();
    const router = open();

    await screen.findByRole('heading', { level: 1, name: 'تسجيل شركة جديدة' });
    fireEvent.keyDown(currency(), { key: 'Enter' });
    fireEvent.click(await screen.findByRole('option', { name: /USD/ }));
    expect(currency()).toHaveTextContent('USD');
    fill();
    create();

    await waitFor(() => expect(router.state.location.pathname).toBe('/account/profile'));
    expect(sent[0]?.company.base_currency_code).toBe('USD');
  });
});

describe('S1-02 Register company, the rest of the screen file', () => {
  it('keeps every value but the passwords after an error', async () => {
    api(() => refused('email_taken', 'البريد الإلكتروني مستخدم', { 'user.email': ['البريد الإلكتروني مستخدم'] }));
    open();

    await screen.findByRole('heading', { level: 1, name: 'تسجيل شركة جديدة' });
    fireEvent.keyDown(currency(), { key: 'Enter' });
    fireEvent.click(await screen.findByRole('option', { name: /JOD/ }));
    fill();
    create();

    await waitFor(() => expect(email()).toHaveAccessibleDescription('البريد الإلكتروني مستخدم'));
    expect(companyName()).toHaveValue(company.name);
    expect(field('الاسم القانوني')).toHaveValue(company.legal_name);
    expect(field('الرقم الضريبي')).toHaveValue(company.tax_number);
    expect(currency()).toHaveTextContent('JOD');
    expect(field('اسم المالك')).toHaveValue(user.name);
    expect(email()).toHaveValue(user.email);
    expect(field('الهاتف')).toHaveValue(user.phone);
    expect(password()).toHaveValue('');
    expect(confirmation()).toHaveValue('');
  });

  it('sums a refusal up at the top and shows each error beside its field', async () => {
    api(() => refused('validation_failed', 'خطأ في البيانات', { 'company.name': ['الاسم طويل'] }));
    open();

    await screen.findByRole('heading', { level: 1, name: 'تسجيل شركة جديدة' });
    fill();
    create();

    expect(await screen.findByRole('alert')).toHaveTextContent('راجع الحقول المظللة');
    expect(companyName()).toHaveAccessibleDescription('الاسم طويل');
    await waitFor(() => expect(companyName()).toHaveFocus());
  });

  it('shows a 422 that names no field of the form at the top', async () => {
    api(() => refused('validation_failed', 'راجع الحقول المظللة', { company: ['قيمة غير صالحة'] }));
    open();

    await screen.findByRole('heading', { level: 1, name: 'تسجيل شركة جديدة' });
    fill();
    create();

    expect(await screen.findByRole('alert')).toHaveTextContent('راجع الحقول المظللة');
  });

  it('asks for the required fields and equal passwords before sending anything', async () => {
    const sent = api();
    open();

    await screen.findByRole('heading', { level: 1, name: 'تسجيل شركة جديدة' });
    fireEvent.change(password(), { target: { value: 'Alamal-2026' } });
    fireEvent.change(confirmation(), { target: { value: 'Alamal-2027' } });
    create();

    await waitFor(() => expect(companyName()).toHaveAccessibleDescription('أدخل اسم الشركة'));
    expect(field('اسم المالك')).toHaveAccessibleDescription('أدخل اسم المالك');
    expect(email()).toHaveAccessibleDescription('أدخل البريد الإلكتروني');
    expect(confirmation()).toHaveAccessibleDescription('كلمتا المرور غير متطابقتين');
    expect(companyName()).toHaveFocus();
    expect(sent).toEqual([]);
  });

  it('shows the wait of too_many_attempts from Retry-After, and keeps the passwords', async () => {
    api(() => HttpResponse.json({ message: 'محاولات كثيرة، حاول بعد قليل', code: 'too_many_attempts' }, { status: 429, headers: { 'Retry-After': '1500' } }));
    open();

    await screen.findByRole('heading', { level: 1, name: 'تسجيل شركة جديدة' });
    fill();
    create();

    expect(await screen.findByRole('alert')).toHaveTextContent('محاولات كثيرة، حاول بعد 25 دقيقة');
    expect(password()).toHaveValue(user.password);
  });

  it('shows the offline message inside the card when the network fails', async () => {
    api(() => HttpResponse.error());
    open();

    await screen.findByRole('heading', { level: 1, name: 'تسجيل شركة جديدة' });
    fill();
    create();

    const alert = await screen.findByRole('alert');
    expect(alert).toHaveTextContent('لا يوجد اتصال بالإنترنت');
    expect(alert).toHaveTextContent('تحقق من اتصالك ثم أعد المحاولة');
  });

  it('is busy while the company is created: the button says so and the fields are disabled', async () => {
    let release: () => void = () => {};
    api();
    server.use(
      http.post('*/api/v1/register', () => new Promise<Response>((resolve) => (release = () => resolve(refused('validation_failed', 'راجع الحقول المظللة', {}))))),
    );
    open();

    await screen.findByRole('heading', { level: 1, name: 'تسجيل شركة جديدة' });
    fill();
    create();

    const busy = await screen.findByRole('button', { name: 'جارٍ إنشاء الشركة' });
    expect(busy).toHaveAttribute('aria-busy', 'true');
    expect(companyName()).toBeDisabled();
    expect(currency()).toBeDisabled();
    expect(password()).toBeDisabled();
    release();
    expect(await screen.findByRole('button', { name: 'إنشاء الشركة' })).toBeEnabled();
  });

  it('has the two sections and the fields as the screen file gives them, in its order, and the link back to sign-in', async () => {
    api();
    open();

    await screen.findByRole('heading', { level: 1, name: 'تسجيل شركة جديدة' });
    const companySection = screen.getByRole('group', { name: 'بيانات الشركة' });
    const ownerSection = screen.getByRole('group', { name: 'بيانات المالك' });
    expect(within(companySection).getAllByRole('textbox').map((box) => box.getAttribute('name'))).toEqual(['company.name', 'company.legal_name', 'company.tax_number']);
    expect(within(companySection).getByRole('combobox', { name: /^عملة الأساس/ })).toHaveAccessibleDescription('يمكن تغييرها من إعدادات الشركة حتى ترحيل أول قيد');
    expect(within(ownerSection).getAllByRole('textbox').map((box) => box.getAttribute('name'))).toEqual(['user.name', 'user.email', 'user.phone']);
    // Company section first in the tab order (part 7).
    expect(companySection.compareDocumentPosition(ownerSection) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();

    expect(field('الرقم الضريبي')).toHaveAttribute('dir', 'ltr');
    expect(email()).toHaveAttribute('dir', 'ltr');
    expect(email()).toHaveAttribute('type', 'email');
    expect(email()).toHaveAttribute('autocomplete', 'email');
    expect(field('الهاتف')).toHaveAttribute('dir', 'ltr');
    expect(field('الهاتف')).toHaveAttribute('inputmode', 'tel');
    expect(password()).toHaveAttribute('type', 'password');
    expect(password()).toHaveAttribute('autocomplete', 'new-password');
    expect(password()).toHaveAccessibleDescription('10 أحرف على الأقل، فيها حروف وأرقام');
    expect(confirmation()).toHaveAttribute('autocomplete', 'new-password');
    for (const required of [companyName(), currency(), field('اسم المالك'), email(), password(), confirmation()]) {
      expect(required).toBeRequired();
    }
    expect(field('الاسم القانوني')).not.toBeRequired();
    expect(screen.getByRole('link', { name: 'لديك حساب؟ تسجيل الدخول' })).toHaveAttribute('href', '/login');
  });

  it('sends a user who is already signed in to their home page', async () => {
    server.use(http.get('*/api/v1/me', () => HttpResponse.json(meAnswers.data_entry)));
    const router = open();

    await waitFor(() => expect(router.state.location.pathname).toBe('/sales-invoices'));
  });
});

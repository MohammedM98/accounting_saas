import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useMemo, useRef, useState } from 'react';
import { FormProvider, useForm } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { Link, useLocation, useNavigate } from 'react-router';
import { FormField } from '@/components/shared/form-field';
import { AuthPage } from '@/components/shared/layout/auth-page';
import * as Button from '@/components/ui/button';
import * as Input from '@/components/ui/input';
import { ApiError } from '@/lib/api';
import { FailureAlert } from '../failure';
import { useResetPassword } from './api';
import { resetPasswordSchema, type ResetPasswordValues } from './schema';

// S1-04 Reset password (docs/screens/S1.md) on AuthPage: the email of the link as text, the new
// password and its confirmation, and "حفظ كلمة المرور". A link without its token or email, or one
// the server refuses, shows its error and "طلب رابط جديد" (S1-03) in place of the form. On success,
// S1-01 with the notice that the password changed.

type ResetLink = { token: string; email: string };

/**
 * The token and email of the link: from the address when the email's link opens the page, then from
 * the history state, where the page moves them so a reload still finds them.
 */
function linkOf(search: string, state: unknown): ResetLink {
  const params = new URLSearchParams(search);
  const kept = (state ?? {}) as Partial<Record<keyof ResetLink, unknown>>;
  const read = (key: keyof ResetLink) => params.get(key) ?? (typeof kept[key] === 'string' ? kept[key] : '');
  return { token: read('token'), email: read('email') };
}

/** A refused link: a 422 on `token` or on the link's `email`, or one that names no password field. */
function refusedLink(error: unknown): error is ApiError {
  if (!(error instanceof ApiError) || error.status !== 422) return false;
  const { errors } = error;
  return Boolean(errors.token?.[0] ?? errors.email?.[0]) || !(errors.password?.[0] ?? errors.password_confirmation?.[0]);
}

export function ResetPasswordPage() {
  const location = useLocation();
  const navigate = useNavigate();
  const link = useMemo(() => linkOf(location.search, location.state), [location.search, location.state]);

  // The token leaves the address bar and the history list at once, so it is not sent on as the
  // Referer of the page's own calls into the server's logs, nor seen over a shoulder.
  const inAddress = location.search !== '';
  useEffect(() => {
    if (inAddress) void navigate('.', { replace: true, state: link.token && link.email ? link : null });
  }, [inAddress, link, navigate]);

  // A new link opened in the same tab starts the form and its answer afresh.
  return <ResetForm key={`${link.token}|${link.email}`} link={link} />;
}

function ResetForm({ link }: { link: ResetLink }) {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const resetting = useResetPassword();
  const form = useForm<ResetPasswordValues>({
    resolver: zodResolver(resetPasswordSchema(t)),
    defaultValues: { password: '', password_confirmation: '' },
  });

  // The field to focus after a refusal: only once the fieldset is enabled again, since a disabled
  // input cannot take focus.
  const [focusNext, setFocusNext] = useState(false);
  const busy = resetting.isPending;
  useEffect(() => {
    if (!busy && focusNext) form.setFocus('password');
  }, [busy, focusNext, form]);

  const failure = resetting.error;
  const dead = refusedLink(failure);
  const valid = link.token !== '' && link.email !== '';

  // A refused link takes the form away with the focused button: "طلب رابط جديد" takes focus.
  const newLink = useRef<HTMLAnchorElement>(null);
  useEffect(() => {
    if (dead) newLink.current?.focus();
  }, [dead]);

  const submit = form.handleSubmit((values) => {
    setFocusNext(false);
    resetting.mutate(
      { ...values, ...link },
      {
        onSuccess: () => void navigate('/login', { replace: true, state: { notice: 'passwordChanged' } }),
        onError: (error) => {
          // The passwords are cleared after any refusal (S1 section 1.2); a 422 on them shows beside them.
          form.reset();
          if (refusedLink(error)) return;
          if (error instanceof ApiError && error.status === 422) {
            (['password', 'password_confirmation'] as const).forEach((name) => {
              const message = error.errors[name]?.[0];
              if (message) form.setError(name, { type: 'server', message });
            });
          }
          setFocusNext(true);
        },
      },
    );
  });

  // At the top: the refused link (the server's message, which asks for a new link), a 429, offline
  // or a 500. A 422 on a password shows beside it.
  let message;
  if (!valid) message = <FailureAlert error={null}>{t('auth.reset.invalid')}</FailureAlert>;
  else if (dead) message = <FailureAlert error={failure}>{failure.errors.token?.[0] ?? t('auth.reset.invalid')}</FailureAlert>;
  else if (failure && !(failure instanceof ApiError && failure.status === 422)) message = <FailureAlert error={failure} />;

  return (
    <AuthPage
      title={t('auth.reset.title')}
      line={valid && (
        <>
          {t('auth.reset.account')} <bdi dir='ltr'>{link.email}</bdi>
        </>
      )}
      message={message}
    >
      {!valid || dead ? (
        <Button.Root asChild variant='primary' mode='filled' size='medium' className='w-full'>
          <Link ref={newLink} to='/forgot-password'>{t('auth.reset.newLink')}</Link>
        </Button.Root>
      ) : (
        <FormProvider {...form}>
          <form noValidate onSubmit={(event) => void submit(event)} className='flex flex-col gap-4'>
            {/* The account the new password is for, so a password manager saves it under that email. */}
            <input type='email' name='email' value={link.email} autoComplete='username' readOnly hidden />
            <fieldset disabled={busy} className='contents'>
              <FormField name='password' label={t('auth.reset.password')} hint={t('auth.reset.passwordHint')} required>
                {(field) => (
                  <Input.Root hasError={field['aria-invalid']}>
                    <Input.Wrapper>
                      <Input.Input {...field} {...form.register('password')} type='password' dir='ltr' autoComplete='new-password' autoFocus />
                    </Input.Wrapper>
                  </Input.Root>
                )}
              </FormField>
              <FormField name='password_confirmation' label={t('auth.reset.confirmation')} required>
                {(field) => (
                  <Input.Root hasError={field['aria-invalid']}>
                    <Input.Wrapper>
                      <Input.Input {...field} {...form.register('password_confirmation')} type='password' dir='ltr' autoComplete='new-password' />
                    </Input.Wrapper>
                  </Input.Root>
                )}
              </FormField>
            </fieldset>
            <Button.Root type='submit' variant='primary' mode='filled' size='medium' className='w-full' disabled={busy} aria-busy={busy}>
              {busy ? t('auth.reset.saving') : t('auth.reset.save')}
            </Button.Root>
          </form>
        </FormProvider>
      )}
    </AuthPage>
  );
}

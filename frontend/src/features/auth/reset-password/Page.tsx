import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useState } from 'react';
import { FormProvider, useForm } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { Link, useLocation, useNavigate } from 'react-router';
import { FormField } from '@/components/shared/form-field';
import { AuthPage } from '@/components/shared/layout/auth-page';
import { StateBlock } from '@/components/shared/state-block';
import * as Button from '@/components/ui/button';
import * as Input from '@/components/ui/input';
import * as LinkButton from '@/components/ui/link-button';
import { ApiError } from '@/lib/api';
import { FailureAlert } from '../failure';
import { useResetPassword } from './api';
import { resetPasswordSchema, type ResetPasswordValues } from './schema';

// S1-04 Reset password (docs/screens/S1.md) on AuthPage: the email of the link as text, the new
// password and its confirmation, "حفظ كلمة المرور", and "طلب رابط جديد" (S1-03) when the link is bad.
// On success, S1-01 with the notice that the password changed.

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

/** A refused link: a 422 that names no password field (`token`, or a malformed `email` in the link). */
function badLink(error: unknown): boolean {
  return error instanceof ApiError && error.status === 422 && !error.errors.password?.[0] && !error.errors.password_confirmation?.[0];
}

export function ResetPasswordPage() {
  const { t } = useTranslation();
  const location = useLocation();
  const navigate = useNavigate();
  const [link] = useState(() => linkOf(location.search, location.state));
  const valid = link.token !== '' && link.email !== '';
  const resetting = useResetPassword();
  const form = useForm<ResetPasswordValues>({
    resolver: zodResolver(resetPasswordSchema(t)),
    defaultValues: { password: '', password_confirmation: '' },
  });

  // The token leaves the address bar and the history list at once, so it is not sent on as the
  // Referer of the page's own calls into the server's logs, nor seen over a shoulder.
  const inAddress = location.search !== '';
  useEffect(() => {
    if (inAddress && valid) void navigate('.', { replace: true, state: link });
  }, [inAddress, valid, link, navigate]);

  // The field to focus after a refusal: only once the fieldset is enabled again, since a disabled
  // input cannot take focus.
  const [focusNext, setFocusNext] = useState(false);
  const busy = resetting.isPending;
  useEffect(() => {
    if (!busy && focusNext) form.setFocus('password');
  }, [busy, focusNext, form]);

  const submit = form.handleSubmit((values) => {
    setFocusNext(false);
    resetting.mutate(
      { ...values, ...link },
      {
        onSuccess: () => void navigate('/login', { replace: true, state: { notice: 'passwordChanged' } }),
        onError: (error) => {
          // The passwords are cleared after any refusal (S1 section 1.2); a 422 on them shows beside them.
          form.reset();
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

  const failure = resetting.error;
  const refusedLink = badLink(failure);
  const newLink = !valid || refusedLink;
  // A refused link says the server's message, which asks for a new link; a 422 on a password shows
  // beside it; anything else (429, offline, 500) shows at the top.
  const besideFields = failure instanceof ApiError && failure.status === 422 && !refusedLink;
  const message = failure && !besideFields
    ? <FailureAlert error={failure}>{failure instanceof ApiError && refusedLink ? (failure.errors.token?.[0] ?? t('auth.reset.invalid')) : undefined}</FailureAlert>
    : undefined;

  return (
    <AuthPage
      title={t('auth.reset.title')}
      line={valid ? <bdi dir='ltr'>{link.email}</bdi> : undefined}
      message={message}
      footer={
        newLink && (
          <LinkButton.Root asChild variant='primary' size='medium'>
            <Link to='/forgot-password'>{t('auth.reset.newLink')}</Link>
          </LinkButton.Root>
        )
      }
    >
      {valid ? (
        <FormProvider {...form}>
          <form noValidate onSubmit={(event) => void submit(event)} className='flex flex-col gap-4'>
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
      ) : (
        <StateBlock state='error' message={t('auth.reset.invalid')} />
      )}
    </AuthPage>
  );
}

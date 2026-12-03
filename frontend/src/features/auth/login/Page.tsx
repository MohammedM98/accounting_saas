import { zodResolver } from '@hookform/resolvers/zod';
import { RiErrorWarningLine, RiEyeLine, RiEyeOffLine, RiInformationLine, RiMailCheckLine, RiMailCloseLine } from '@remixicon/react';
import { useEffect, useState, type ReactNode } from 'react';
import { Controller, FormProvider, useForm } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { Link, Navigate, useLocation, useNavigate } from 'react-router';
import { FormField } from '@/components/shared/form-field';
import { AuthPage } from '@/components/shared/layout/auth-page';
import * as Alert from '@/components/ui/alert';
import * as Button from '@/components/ui/button';
import * as Checkbox from '@/components/ui/checkbox';
import * as CompactButton from '@/components/ui/compact-button';
import * as Input from '@/components/ui/input';
import * as Label from '@/components/ui/label';
import * as LinkButton from '@/components/ui/link-button';
import { ApiError } from '@/lib/api';
import { useMe } from '@/lib/permissions';
import { useSignIn } from './api';
import { loginSchema, type LoginValues } from './schema';

// S1-01 Login (docs/screens/S1.md) on AuthPage: the notice that brought the user here, the email, the
// password with its show button, "تذكرني", "دخول", and the links to S1-03 and S1-02.

type Notice = 'sessionEnded' | 'verified' | 'linkNotUsed';

/** The page a 401 sent the user from (lib/api), only when it is a page of this app other than this one. */
function returnTarget(search: string): URL | null {
  const value = new URLSearchParams(search).get('return');
  if (!value?.startsWith('/')) return null;
  const url = new URL(value, window.location.origin);
  return url.origin === window.location.origin && url.pathname !== '/login' ? url : null;
}

// The email link sends the browser to `/?verified=1` or `/?verified=0` (decision 46), and the shell's 401
// brings a signed-out user here with that path to return to. Any other page means the session ended.
function noticeOf(target: URL | null): Notice | null {
  if (!target) return null;
  const verified = target.searchParams.get('verified');
  if (verified === '1') return 'verified';
  if (verified === '0') return 'linkNotUsed';
  return target.pathname === '/' ? null : 'sessionEnded';
}

const NOTICE = {
  sessionEnded: { status: 'information', icon: RiInformationLine },
  verified: { status: 'success', icon: RiMailCheckLine },
  linkNotUsed: { status: 'warning', icon: RiMailCloseLine },
} as const;

/** Whole minutes to wait, from `Retry-After` in seconds; at least one. */
function minutes(seconds: number): number {
  return Math.max(1, Math.ceil(seconds / 60));
}

export function LoginPage() {
  const { t } = useTranslation();
  const location = useLocation();
  const navigate = useNavigate();
  const { data: me } = useMe();
  const target = returnTarget(location.search);
  const notice = noticeOf(target);
  const to = target ? target.pathname + target.search + target.hash : '/';
  const signIn = useSignIn(to);
  const [shown, setShown] = useState(false);
  const form = useForm<LoginValues>({
    resolver: zodResolver(loginSchema(t)),
    defaultValues: { email: '', password: '', remember: false },
  });

  // The field to focus after a refusal: only once the fieldset is enabled again, since a disabled
  // input cannot take focus.
  const [focusNext, setFocusNext] = useState<keyof LoginValues | null>(null);
  const busy = signIn.isPending;
  useEffect(() => {
    if (!busy && focusNext) form.setFocus(focusNext);
  }, [busy, focusNext, form]);

  // Already signed in: home, or the page to return to (part head, "Who"). Not while this page is
  // signing in, which goes itself.
  if (me && signIn.isIdle) return <Navigate to={to} replace />;

  const submit = form.handleSubmit((values) => {
    setFocusNext(null);
    signIn.mutate(values, {
      onSuccess: (to) => void navigate(to, { replace: true }),
      onError: (error) => {
        if (!(error instanceof ApiError) || error.status !== 422) return;
        if (error.code === 'invalid_credentials') {
          // Beside the email; the email stays, the password is cleared and takes focus (parts 3 and 7).
          form.setError('email', { type: 'server', message: error.errors.email?.[0] ?? error.message });
          form.resetField('password');
          setFocusNext('password');
          return;
        }
        const fields = (['email', 'password'] as const).filter((name) => error.errors[name]?.[0]);
        fields.forEach((name) => form.setError(name, { type: 'server', message: error.errors[name]?.[0] }));
        setFocusNext(fields[0] ?? null);
      },
    });
  });

  const failure = signIn.error;
  // A 422 shows beside its fields; one that names no field of this form shows at the top.
  const besideFields = failure instanceof ApiError && failure.status === 422
    && (failure.code === 'invalid_credentials' || Boolean(failure.errors.email ?? failure.errors.password));
  const message = (() => {
    if (!failure || besideFields) return null;
    let text: ReactNode = t('errors.server.title');
    if (failure instanceof ApiError) {
      const wait = failure.retryAfter;
      if (failure.status === 0) {
        text = (
          <span className='flex flex-col'>
            <span>{t('errors.offline.title')}</span>
            <span>{t('errors.offline.text')}</span>
          </span>
        );
      } else if (failure.code === 'account_locked' && wait !== null) {
        text = t('auth.login.locked', { count: minutes(wait) });
      } else if (failure.code === 'too_many_attempts' && wait !== null) {
        text = t('auth.login.tooMany', { count: minutes(wait) });
      } else if (failure.message) {
        text = failure.message;
      }
    }
    return (
      <Alert.Root role='alert' variant='lighter' status='error' size='small'>
        <Alert.Icon as={RiErrorWarningLine} />
        {text}
      </Alert.Root>
    );
  })();

  return (
    <AuthPage
      title={t('auth.login.title')}
      message={
        message ??
        (notice && (
          <Alert.Root role='status' variant='lighter' status={NOTICE[notice].status} size='small'>
            <Alert.Icon as={NOTICE[notice].icon} />
            {t(`auth.login.${notice}`)}
          </Alert.Root>
        ))
      }
      footer={
        <>
          <LinkButton.Root asChild variant='primary' size='medium'>
            <Link to='/forgot-password'>{t('auth.login.forgot')}</Link>
          </LinkButton.Root>
          <LinkButton.Root asChild variant='gray' size='medium'>
            <Link to='/register'>{t('auth.login.register')}</Link>
          </LinkButton.Root>
        </>
      }
    >
      <FormProvider {...form}>
        <form noValidate onSubmit={(event) => void submit(event)} className='flex flex-col gap-4'>
          <fieldset disabled={busy} className='contents'>
            <FormField name='email' label={t('auth.login.email')} required>
              {(field) => (
                <Input.Root hasError={field['aria-invalid']}>
                  <Input.Wrapper>
                    <Input.Input {...field} {...form.register('email')} type='email' dir='ltr' autoComplete='username' autoFocus />
                  </Input.Wrapper>
                </Input.Root>
              )}
            </FormField>
            <FormField name='password' label={t('auth.login.password')} required>
              {(field) => (
                <Input.Root hasError={field['aria-invalid']}>
                  <Input.Wrapper>
                    <Input.Input
                      {...field}
                      {...form.register('password')}
                      type={shown ? 'text' : 'password'}
                      dir='ltr'
                      autoComplete='current-password'
                    />
                    <CompactButton.Root
                      type='button'
                      variant='ghost'
                      size='medium'
                      aria-label={t(shown ? 'auth.login.hide' : 'auth.login.show')}
                      onClick={() => setShown((now) => !now)}
                    >
                      <CompactButton.Icon as={shown ? RiEyeOffLine : RiEyeLine} />
                    </CompactButton.Root>
                  </Input.Wrapper>
                </Input.Root>
              )}
            </FormField>
            <div className='flex items-center gap-2'>
              <Controller
                control={form.control}
                name='remember'
                render={({ field }) => (
                  <Checkbox.Root id='login-remember' name={field.name} checked={field.value} onCheckedChange={(checked) => field.onChange(checked === true)} onBlur={field.onBlur} />
                )}
              />
              <Label.Root htmlFor='login-remember'>{t('auth.login.remember')}</Label.Root>
            </div>
          </fieldset>
          <Button.Root type='submit' variant='primary' mode='filled' size='medium' className='w-full' disabled={busy} aria-busy={busy}>
            {busy ? t('auth.login.signingIn') : t('auth.login.signIn')}
          </Button.Root>
        </form>
      </FormProvider>
    </AuthPage>
  );
}

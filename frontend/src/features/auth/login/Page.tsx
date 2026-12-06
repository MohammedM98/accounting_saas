import { zodResolver } from '@hookform/resolvers/zod';
import { RiEyeLine, RiEyeOffLine, RiInformationLine, RiLockPasswordLine, RiMailCheckLine, RiMailCloseLine } from '@remixicon/react';
import { useEffect, useState } from 'react';
import { Controller, FormProvider, useForm, useWatch } from 'react-hook-form';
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
import { FailureAlert, minutes } from '../failure';
import { useSignIn } from './api';
import { loginSchema, type LoginValues } from './schema';

// S1-01 Login (docs/screens/S1.md) on AuthPage: the notice that brought the user here, the email, the
// password with its show button, "تذكرني", "دخول", and the links to S1-03 and S1-02.

type Notice = 'sessionEnded' | 'verified' | 'linkNotUsed' | 'passwordChanged';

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

/** S1-04 comes here after a reset with the notice in the history state (S1-04, flow). */
function stateNotice(state: unknown): Notice | null {
  return (state as { notice?: unknown } | null)?.notice === 'passwordChanged' ? 'passwordChanged' : null;
}

const NOTICE = {
  sessionEnded: { status: 'information', icon: RiInformationLine },
  verified: { status: 'success', icon: RiMailCheckLine },
  linkNotUsed: { status: 'warning', icon: RiMailCloseLine },
  passwordChanged: { status: 'success', icon: RiLockPasswordLine },
} as const;

export function LoginPage() {
  const { t } = useTranslation();
  const location = useLocation();
  const navigate = useNavigate();
  const { data: me } = useMe();
  const target = returnTarget(location.search);
  // The notice S1-04 sends is read once, then leaves the history entry, so a reload or Back does not
  // say again that the password just changed.
  const [changed] = useState(() => stateNotice(location.state));
  const notice = changed ?? noticeOf(target);
  const to = target ? target.pathname + target.search + target.hash : '/';
  const signIn = useSignIn(to);
  const [shown, setShown] = useState(false);
  const form = useForm<LoginValues>({
    resolver: zodResolver(loginSchema(t)),
    defaultValues: { email: '', password: '', remember: false },
  });
  const typedEmail = useWatch({ control: form.control, name: 'email' });

  const carried = stateNotice(location.state) !== null;
  useEffect(() => {
    if (carried) void navigate({ search: location.search }, { replace: true, state: null });
  }, [carried, location.search, navigate]);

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
  const locked = failure instanceof ApiError && failure.code === 'account_locked' && failure.retryAfter !== null;
  const message = failure && !besideFields && (
    <FailureAlert error={failure}>{locked ? t('auth.login.locked', { count: minutes(failure.retryAfter ?? 0) }) : undefined}</FailureAlert>
  );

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
            {/* The email typed so far goes with it in the history state, not the address (S1-03 part 2). */}
            <Link to='/forgot-password' state={{ email: typedEmail }}>{t('auth.login.forgot')}</Link>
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
                  {/* A div, not the wrapper's label: a second label would add the show button's name to the field's.
                      A click on the box still puts the cursor in the field, as the label did. */}
                  <Input.Wrapper asChild>
                    <div onClick={(event) => event.target === event.currentTarget && event.currentTarget.querySelector('input')?.focus()}>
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
                    </div>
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

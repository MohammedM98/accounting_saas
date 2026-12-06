import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useState } from 'react';
import { FormProvider, useForm } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { Link, Navigate, useLocation, useNavigate } from 'react-router';
import { FormField } from '@/components/shared/form-field';
import { AuthPage } from '@/components/shared/layout/auth-page';
import * as Button from '@/components/ui/button';
import * as Input from '@/components/ui/input';
import * as LinkButton from '@/components/ui/link-button';
import { ApiError } from '@/lib/api';
import { FailureAlert, minutes } from '../failure';
import { returnTarget } from '../login/api';
import { useMe } from '@/lib/permissions';
import { useChallenge } from './api';
import { challengeSchema, type ChallengeField, type ChallengeValues } from './schema';

// S1-05 Two-factor challenge (docs/screens/S1.md) on AuthPage: the code from the authenticator app, or
// in its place a recovery code, "تحقق", and the link back to S1-01. S1-01 opens it with the pending
// sign-in in the history state; without it the page sends the user to S1-01 (part head, "Who").

export function TwoFactorPage() {
  const location = useLocation();
  const { data: me } = useMe();
  const [field, setField] = useState<ChallengeField>('code');
  // One answer for both fields, so a 429 at the top stays when the user swaps to the other field.
  const challenge = useChallenge();
  // The page to return to after the code, which S1-01 passed on; S1-01 gets it back with the user.
  const target = returnTarget(location.search);
  const to = target ? target.pathname + target.search + target.hash : '/';
  const login = target ? `/login?return=${encodeURIComponent(to)}` : '/login';

  // Already signed in (the code was accepted in another tab): on to the page, as S1-01 does. Not while
  // this page is signing in, which goes itself.
  if (me && challenge.isIdle) return <Navigate to={to} replace />;
  if ((location.state as { pending?: unknown } | null)?.pending !== true) return <Navigate to={login} replace />;

  // Each swap starts its field afresh: empty, no error, focused.
  return (
    <ChallengeForm
      key={field}
      field={field}
      challenge={challenge}
      to={to}
      login={login}
      onSwap={() => setField((now) => (now === 'code' ? 'recovery_code' : 'code'))}
    />
  );
}

type FormProps = { field: ChallengeField; challenge: ReturnType<typeof useChallenge>; to: string; login: string; onSwap: () => void };

function ChallengeForm({ field, challenge, to, login, onSwap }: FormProps) {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const form = useForm<ChallengeValues>({
    resolver: zodResolver(challengeSchema(t, field)),
    defaultValues: { value: '' },
  });
  const code = field === 'code';

  // The field takes focus again after a refusal, once the fieldset is enabled again, since a disabled
  // input cannot take focus.
  const [focusNext, setFocusNext] = useState(false);
  const busy = challenge.isPending;
  useEffect(() => {
    if (!busy && focusNext) form.setFocus('value');
  }, [busy, focusNext, form]);

  const submit = form.handleSubmit(({ value }) => {
    setFocusNext(false);
    challenge.mutate(
      { [field]: value },
      {
        onSuccess: () => void navigate(to, { replace: true }),
        onError: (error) => {
          // The pending sign-in expired or is gone: back to S1-01 with a notice (part 3).
          if (error instanceof ApiError && error.status === 401) {
            void navigate(login, { replace: true, state: { notice: 'challengeExpired' } });
            return;
          }
          // `two_factor_invalid` beside the field, which is cleared (part 3).
          if (error instanceof ApiError && error.status === 422) {
            form.reset();
            form.setError('value', { type: 'server', message: error.errors[field]?.[0] ?? error.message });
          }
          setFocusNext(true);
        },
      },
    );
  });

  // At the top: a 429 (too many codes, or the account locked by five wrong ones), 403, offline or 500.
  const failure = challenge.error;
  const locked = failure instanceof ApiError && failure.code === 'account_locked' && failure.retryAfter !== null;
  const message = failure && !(failure instanceof ApiError && (failure.status === 422 || failure.status === 401)) && (
    <FailureAlert error={failure}>{locked ? t('auth.login.locked', { count: minutes(failure.retryAfter ?? 0) }) : undefined}</FailureAlert>
  );

  return (
    <AuthPage
      title={t('auth.twoFactor.title')}
      line={t(code ? 'auth.twoFactor.line' : 'auth.twoFactor.recoveryLine')}
      message={message}
      footer={
        <>
          <LinkButton.Root type='button' variant='primary' size='medium' onClick={onSwap} disabled={busy}>
            {t(code ? 'auth.twoFactor.useRecovery' : 'auth.twoFactor.useCode')}
          </LinkButton.Root>
          <LinkButton.Root asChild variant='gray' size='medium'>
            <Link to={login}>{t('auth.twoFactor.back')}</Link>
          </LinkButton.Root>
        </>
      }
    >
      <FormProvider {...form}>
        <form noValidate onSubmit={(event) => void submit(event)} className='flex flex-col gap-4'>
          <fieldset disabled={busy} className='contents'>
            <FormField name='value' label={t(code ? 'auth.twoFactor.code' : 'auth.twoFactor.recovery')} hint={code ? t('auth.twoFactor.codeHint') : undefined} required>
              {(props) => (
                <Input.Root hasError={props['aria-invalid']}>
                  <Input.Wrapper>
                    {code ? (
                      <Input.Input {...props} {...form.register('value')} type='text' dir='ltr' inputMode='numeric' autoComplete='one-time-code' autoFocus />
                    ) : (
                      <Input.Input {...props} {...form.register('value')} type='text' dir='ltr' autoComplete='off' autoCapitalize='none' spellCheck={false} autoFocus />
                    )}
                  </Input.Wrapper>
                </Input.Root>
              )}
            </FormField>
          </fieldset>
          <Button.Root type='submit' variant='primary' mode='filled' size='medium' className='w-full' disabled={busy} aria-busy={busy}>
            {busy ? t('auth.twoFactor.verifying') : t('auth.twoFactor.verify')}
          </Button.Root>
        </form>
      </FormProvider>
    </AuthPage>
  );
}

import { zodResolver } from '@hookform/resolvers/zod';
import { RiMailLine } from '@remixicon/react';
import { useEffect, useRef, useState } from 'react';
import { FormProvider, useForm } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { Link, useLocation, useNavigate } from 'react-router';
import { FormField } from '@/components/shared/form-field';
import { AuthPage } from '@/components/shared/layout/auth-page';
import * as Alert from '@/components/ui/alert';
import * as Button from '@/components/ui/button';
import * as Input from '@/components/ui/input';
import * as LinkButton from '@/components/ui/link-button';
import { ApiError } from '@/lib/api';
import { FailureAlert } from '../failure';
import { useSendResetLink } from './api';
import { forgotPasswordSchema, type ForgotPasswordValues } from './schema';

// S1-03 Forgot password (docs/screens/S1.md) on AuthPage: the help line, the email (carried over from
// S1-01 in the history state, so it never sits in the address), "إرسال الرابط", and the link back to
// S1-01. Once sent, the one success text replaces the form whatever the email was.

/** The email S1-01's link carries, when the user had typed one. */
function carriedEmail(state: unknown): string {
  const value = (state as { email?: unknown } | null)?.email;
  return typeof value === 'string' ? value.trim() : '';
}

/** A 422 on the email shows beside it; anything else (429, offline, 500) shows at the top. */
function fieldMessage(error: unknown): string | undefined {
  return error instanceof ApiError && error.status === 422 ? error.errors.email?.[0] : undefined;
}

export function ForgotPasswordPage() {
  const { t } = useTranslation();
  const location = useLocation();
  const navigate = useNavigate();
  const sending = useSendResetLink();
  const form = useForm<ForgotPasswordValues>({
    resolver: zodResolver(forgotPasswordSchema(t)),
    defaultValues: { email: carriedEmail(location.state) },
  });

  // Once the field holds it, the email leaves the history entry, so Back, Forward or a restored
  // session on a shared computer does not bring it back.
  const carried = location.state !== null && location.state !== undefined;
  useEffect(() => {
    if (carried) void navigate('.', { replace: true, state: null });
  }, [carried, navigate]);

  // The field to focus after a refusal: only once the fieldset is enabled again, since a disabled
  // input cannot take focus.
  const [focusNext, setFocusNext] = useState(false);
  const busy = sending.isPending;
  useEffect(() => {
    if (!busy && focusNext) form.setFocus('email');
  }, [busy, focusNext, form]);

  // The form leaves with the button that had focus: the success text takes it, and is read out.
  const done = useRef<HTMLDivElement>(null);
  const sent = sending.isSuccess;
  useEffect(() => {
    if (sent) done.current?.focus();
  }, [sent]);

  const submit = form.handleSubmit((values) => {
    setFocusNext(false);
    sending.mutate(values, {
      // The disabled button lost focus while sending: it goes back to the email after any refusal.
      onError: (error) => {
        const message = fieldMessage(error);
        if (message) form.setError('email', { type: 'server', message });
        setFocusNext(true);
      },
    });
  });

  const failure = sending.error;

  return (
    <AuthPage
      title={t('auth.forgot.title')}
      line={sent ? undefined : t('auth.forgot.line')}
      message={failure && !fieldMessage(failure) ? <FailureAlert error={failure} /> : undefined}
      footer={
        <LinkButton.Root asChild variant='gray' size='medium'>
          <Link to='/login'>{t('auth.forgot.back')}</Link>
        </LinkButton.Root>
      }
    >
      {sent ? (
        <Alert.Root ref={done} tabIndex={-1} role='status' variant='lighter' status='success' size='small'>
          <Alert.Icon as={RiMailLine} />
          {t('auth.forgot.sent')}
        </Alert.Root>
      ) : (
        <FormProvider {...form}>
          <form noValidate onSubmit={(event) => void submit(event)} className='flex flex-col gap-4'>
            <fieldset disabled={busy} className='contents'>
              <FormField name='email' label={t('auth.forgot.email')} required>
                {(field) => (
                  <Input.Root hasError={field['aria-invalid']}>
                    <Input.Wrapper>
                      <Input.Input {...field} {...form.register('email')} type='email' dir='ltr' autoComplete='username' autoFocus />
                    </Input.Wrapper>
                  </Input.Root>
                )}
              </FormField>
            </fieldset>
            <Button.Root type='submit' variant='primary' mode='filled' size='medium' className='w-full' disabled={busy} aria-busy={busy}>
              {busy ? t('auth.forgot.sending') : t('auth.forgot.send')}
            </Button.Root>
          </form>
        </FormProvider>
      )}
    </AuthPage>
  );
}

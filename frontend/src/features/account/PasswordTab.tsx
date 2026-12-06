import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useState } from 'react';
import { FormProvider, useForm } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { FormField } from '@/components/shared/form-field';
import { FormSection } from '@/components/shared/layout/form-page';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import * as Input from '@/components/ui/input';
import { ApiError } from '@/lib/api';
import { FailureAlert, minutes } from '../auth/failure';
import { useChangePassword } from './api';
import { passwordSchema, type PasswordValues } from './schema';
import type { TabParts } from './Page';

// The password tab of S1-07: the current password, the new one and its confirmation, and "تغيير كلمة
// المرور". The server ends every other session of the user (SB-07). It stays in a read-only company
// (V-33, owner's decision 3). A wrong current password is `invalid_credentials` beside it and counts
// toward the lock (decision 54): after five, a 429 `account_locked` at the top with the minutes.

type Name = keyof PasswordValues;
const EMPTY: PasswordValues = { current_password: '', password: '', password_confirmation: '' };

export function usePasswordTab(email: string): TabParts {
  const { t } = useTranslation();
  const change = useChangePassword();
  const form = useForm<PasswordValues>({ resolver: zodResolver(passwordSchema(t)), defaultValues: EMPTY });
  const busy = change.isPending;

  // The refused field takes focus once the fieldset is enabled again.
  const [focusNext, setFocusNext] = useState<Name | null>(null);
  useEffect(() => {
    if (!busy && focusNext) form.setFocus(focusNext);
  }, [busy, focusNext, form]);

  const submit = form.handleSubmit((values) => {
    setFocusNext(null);
    change.mutate(values, {
      onSuccess: () => {
        form.reset(EMPTY);
        // The fieldset was disabled while changing: the focus goes back to the first field.
        setFocusNext('current_password');
        toast.show({ message: t('account.password.changed') });
      },
      onError: (error) => {
        if (!(error instanceof ApiError && error.status === 422)) {
          setFocusNext('current_password');
          return;
        }
        // A refused secret is cleared: the current password alone, or the new one with its confirmation.
        const refused = (['current_password', 'password', 'password_confirmation'] as const).filter((name) => error.errors[name]?.[0]);
        if (refused.length === 0) return;
        if (refused.includes('current_password')) form.resetField('current_password', { defaultValue: '' });
        if (refused.some((name) => name !== 'current_password')) {
          form.resetField('password', { defaultValue: '' });
          form.resetField('password_confirmation', { defaultValue: '' });
        }
        for (const name of refused) form.setError(name, { type: 'server', message: error.errors[name]?.[0] });
        setFocusNext(refused[0] ?? null);
      },
    });
  });

  const failure = change.error;
  const locked = failure instanceof ApiError && failure.code === 'account_locked' && failure.retryAfter !== null;
  // A field in error (the browser's check or a 422) adds a short summary here (S1 section 1.2).
  const invalid = Object.keys(form.formState.errors).length > 0;
  const message = invalid ? (
    <FailureAlert error={null}>{t('account.summary')}</FailureAlert>
  ) : (
    // A 422 with no field of this tab, the lock with its minutes, too many tries, offline, 500.
    failure && <FailureAlert error={failure}>{locked ? t('auth.login.locked', { count: minutes(failure.retryAfter ?? 0) }) : undefined}</FailureAlert>
  );

  const secret = (name: Name, label: string, autoComplete: string, hint?: string) => (
    <FormField name={name} label={label} hint={hint} required>
      {(props) => (
        <Input.Root hasError={props['aria-invalid']}>
          <Input.Wrapper>
            <Input.Input {...props} {...form.register(name)} type='password' dir='ltr' autoComplete={autoComplete} />
          </Input.Wrapper>
        </Input.Root>
      )}
    </FormField>
  );

  const body = (
    <FormProvider {...form}>
      <fieldset disabled={busy} className='contents'>
        <FormSection title={t('account.password.section')} line={t('account.password.line')}>
          {/* The account the password is for, so a password manager saves it under that email. */}
          <input type='email' name='username' value={email} autoComplete='username' readOnly hidden />
          {secret('current_password', t('account.password.current'), 'current-password')}
          {secret('password', t('account.password.new'), 'new-password', t('auth.reset.passwordHint'))}
          {secret('password_confirmation', t('account.password.confirmation'), 'new-password')}
        </FormSection>
      </fieldset>
    </FormProvider>
  );

  return {
    body,
    message,
    save: (
      <Button.Root type='submit' variant='primary' mode='filled' size='small' disabled={busy} aria-busy={busy}>
        {busy ? t('account.password.changing') : t('account.password.change')}
      </Button.Root>
    ),
    onSubmit: (event) => void submit(event),
  };
}

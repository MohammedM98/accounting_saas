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
        toast.show({ message: t('account.password.changed') });
      },
      onError: (error) => {
        if (!(error instanceof ApiError && error.status === 422)) {
          setFocusNext('current_password');
          return;
        }
        // A refused secret is cleared: the current password alone, or the new one with its confirmation.
        const current = error.errors.current_password?.[0];
        const weak = error.errors.password?.[0] ?? error.errors.password_confirmation?.[0];
        if (current) form.resetField('current_password', { defaultValue: '' });
        if (weak) {
          form.resetField('password', { defaultValue: '' });
          form.resetField('password_confirmation', { defaultValue: '' });
        }
        if (current) form.setError('current_password', { type: 'server', message: current });
        if (weak) form.setError('password', { type: 'server', message: weak });
        setFocusNext(current ? 'current_password' : 'password');
      },
    });
  });

  // At the top: the lock with its minutes, too many tries, offline, 500.
  const failure = change.error;
  const locked = failure instanceof ApiError && failure.code === 'account_locked' && failure.retryAfter !== null;
  const message = failure && !(failure instanceof ApiError && failure.status === 422) && (
    <FailureAlert error={failure}>{locked ? t('auth.login.locked', { count: minutes(failure.retryAfter ?? 0) }) : undefined}</FailureAlert>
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

import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useState } from 'react';
import { Controller, FormProvider, useForm, type FieldPath } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { Link, Navigate, useNavigate } from 'react-router';
import { FormField } from '@/components/shared/form-field';
import { AuthPage, AuthPageAction } from '@/components/shared/layout/auth-page';
import { FormSection } from '@/components/shared/layout/form-page';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import * as Input from '@/components/ui/input';
import * as LinkButton from '@/components/ui/link-button';
import * as Select from '@/components/ui/select';
import { ApiError } from '@/lib/api';
import { useMe } from '@/lib/permissions';
import { FailureAlert } from '../failure';
import { useRegister } from './api';
import { CURRENCIES, registerSchema, type RegisterValues } from './schema';

// S1-02 Register company (docs/screens/S1.md) on AuthPage: the company's section, the owner's section,
// "إنشاء الشركة", and the link back to S1-01. Success opens S1-12, the next step of F2, with the
// notice (PK-03-P4-03).

type Name = FieldPath<RegisterValues>;

// Every field in the visual order, which is the tab order (part 7): the first one the server refused
// takes focus, and an error keyed by one of these names shows beside it.
const FIELDS: Name[] = [
  'company.name',
  'company.legal_name',
  'company.tax_number',
  'company.base_currency_code',
  'user.name',
  'user.email',
  'user.phone',
  'user.password',
  'user.password_confirmation',
];

const EMPTY: RegisterValues = {
  company: { name: '', legal_name: '', tax_number: '', base_currency_code: 'ILS' },
  user: { name: '', email: '', phone: '', password: '', password_confirmation: '' },
};

export function RegisterPage() {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const { data: me } = useMe();
  const registration = useRegister();
  const form = useForm<RegisterValues>({ resolver: zodResolver(registerSchema(t)), defaultValues: EMPTY });

  // The field to focus after a refusal: only once the fieldset is enabled again, since a disabled
  // input cannot take focus.
  const [focusNext, setFocusNext] = useState<Name | null>(null);
  const busy = registration.isPending;
  useEffect(() => {
    if (!busy && focusNext) form.setFocus(focusNext);
  }, [busy, focusNext, form]);

  // Already signed in: home (part head, "Who"). Not while this page registers, which goes itself.
  if (me && registration.isIdle) return <Navigate to='/' replace />;

  const submit = form.handleSubmit((values) => {
    setFocusNext(null);
    registration.mutate(values, {
      onSuccess: () => {
        toast.show({ message: t('auth.register.created') });
        void navigate('/settings/company', { replace: true });
      },
      onError: (error) => {
        if (!(error instanceof ApiError) || error.status !== 422) return;
        // Every typed value stays but the two passwords (part 4); then each error beside its field.
        form.resetField('user.password');
        form.resetField('user.password_confirmation');
        const refused = FIELDS.filter((name) => error.errors[name]?.[0]);
        refused.forEach((name) => form.setError(name, { type: 'server', message: error.errors[name]?.[0] }));
        setFocusNext(refused[0] ?? null);
      },
    });
  });

  const failure = registration.error;
  const besideFields = failure instanceof ApiError && failure.status === 422 && FIELDS.some((name) => failure.errors[name]?.[0]);

  const text = (name: Name, type: 'text' | 'email' | 'password', props: Record<string, string | boolean> = {}) => (
    <FormField name={name} label={t(`auth.register.${LABEL[name]}`)} required={REQUIRED.has(name)} hint={HINT[name] && t(`auth.register.${HINT[name]}`)}>
      {(field) => (
        <Input.Root hasError={field['aria-invalid']}>
          <Input.Wrapper>
            <Input.Input {...field} {...form.register(name)} type={type} {...props} />
          </Input.Wrapper>
        </Input.Root>
      )}
    </FormField>
  );

  return (
    <AuthPage
      wide
      title={t('auth.register.title')}
      // A refusal: a 422 beside its fields with a short summary here (S1 section 1.2), a 429 with its wait.
      message={failure && <FailureAlert error={failure}>{besideFields ? t('auth.register.summary') : undefined}</FailureAlert>}
      footer={
        <LinkButton.Root asChild variant='gray' size='medium'>
          <Link to='/login'>{t('auth.register.haveAccount')}</Link>
        </LinkButton.Root>
      }
    >
      <FormProvider {...form}>
        <form noValidate onSubmit={(event) => void submit(event)} className='flex flex-col gap-6'>
          <fieldset disabled={busy} className='contents'>
            <FormSection title={t('auth.register.company')}>
              {text('company.name', 'text', { autoComplete: 'organization', autoFocus: true })}
              <div className='grid gap-4 sm:grid-cols-2'>
                {text('company.legal_name', 'text')}
                {text('company.tax_number', 'text', { dir: 'ltr' })}
              </div>
              <FormField name='company.base_currency_code' label={t('auth.register.baseCurrency')} required hint={t('auth.register.baseCurrencyHint')}>
                {({ required, ...field }) => (
                  <Controller
                    control={form.control}
                    name='company.base_currency_code'
                    render={({ field: { ref, value, onChange, onBlur } }) => (
                      <Select.Root value={value} onValueChange={onChange} disabled={busy} hasError={field['aria-invalid']}>
                        <Select.Trigger {...field} ref={ref} onBlur={onBlur} aria-required={required}>
                          <Select.Value />
                        </Select.Trigger>
                        <Select.Content>
                          {CURRENCIES.map((code) => (
                            <Select.Item key={code} value={code}>
                              {t(`auth.register.currencies.${code}`)}
                            </Select.Item>
                          ))}
                        </Select.Content>
                      </Select.Root>
                    )}
                  />
                )}
              </FormField>
            </FormSection>
            <FormSection title={t('auth.register.owner')}>
              {text('user.name', 'text', { autoComplete: 'name' })}
              <div className='grid gap-4 sm:grid-cols-2'>
                {text('user.email', 'email', { dir: 'ltr', autoComplete: 'email' })}
                {text('user.phone', 'text', { dir: 'ltr', inputMode: 'tel', autoComplete: 'tel' })}
              </div>
              <div className='grid gap-4 sm:grid-cols-2'>
                {text('user.password', 'password', { dir: 'ltr', autoComplete: 'new-password' })}
                {text('user.password_confirmation', 'password', { dir: 'ltr', autoComplete: 'new-password' })}
              </div>
            </FormSection>
          </fieldset>
          <AuthPageAction>
            <Button.Root type='submit' variant='primary' mode='filled' size='medium' disabled={busy} aria-busy={busy}>
              {busy ? t('auth.register.creating') : t('auth.register.create')}
            </Button.Root>
          </AuthPageAction>
        </form>
      </FormProvider>
    </AuthPage>
  );
}

const LABEL: Partial<Record<Name, string>> = {
  'company.name': 'companyName',
  'company.legal_name': 'legalName',
  'company.tax_number': 'taxNumber',
  'user.name': 'ownerName',
  'user.email': 'email',
  'user.phone': 'phone',
  'user.password': 'password',
  'user.password_confirmation': 'confirmation',
};

const HINT: Partial<Record<Name, string>> = { 'user.password': 'passwordHint' };

const REQUIRED = new Set<Name>(['company.name', 'user.name', 'user.email', 'user.password', 'user.password_confirmation']);

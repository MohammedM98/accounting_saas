import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useState, type FormEvent, type ReactNode } from 'react';
import { Controller, FormProvider, useForm, type FieldPath } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { FormField } from '@/components/shared/form-field';
import { FormFacts, FormSection } from '@/components/shared/layout/form-page';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import * as Input from '@/components/ui/input';
import * as Select from '@/components/ui/select';
import * as Textarea from '@/components/ui/textarea';
import { ApiError } from '@/lib/api';
import { FailureAlert } from '@/features/auth/failure';
import { useActiveCurrencies } from '@/features/currencies/api';
import { fieldRefusals, useSaveSettings, type Settings } from './api';
import { LogoField } from './LogoField';
import { companyForm, companySchema, type CompanyForm, type CompanyValues } from './schema';

// The company data tab of S1-12 (part 1, item 4): "الهوية", "التواصل" and "الطباعة", and "حفظ" at the end.
// The country and the time zone are text. The base currency is a select of the company's active
// currencies (decision 75), each by its code and Arabic name as in S2-02's select (decision 88),
// disabled with its line once the server answers `base_currency_locked`: any entry, a draft included (V-09, decision 123).
// A refused field shows beside it, anything else at the top. A read-only company sees every field
// locked and no "حفظ", "رفع" or "إزالة" (part 4).

/** What a tab gives the page: its sections, "حفظ", the submit and the message at the top. */
export type TabParts = { body: ReactNode; save?: ReactNode; onSubmit?: (event: FormEvent<HTMLFormElement>) => void; message?: ReactNode };

type Field = FieldPath<CompanyForm>;
const FIELDS: Field[] = [
  'company.name',
  'company.legal_name',
  'company.tax_number',
  'company.base_currency_code',
  'settings.company_address',
  'settings.company_phone',
  'settings.company_email',
  'settings.invoice_footer',
];

/** The fields of this tab a refusal names, with their messages: a 422 on its fields, or V-09 on the currency. */
function refusalsOf(error: unknown): Partial<Record<Field, string>> {
  if (!(error instanceof ApiError)) return {};
  if (error.code === 'base_currency_locked') return { 'company.base_currency_code': error.message };
  return fieldRefusals(error, FIELDS);
}

export function CompanyTab({ data, readOnly, children }: { data: Settings; readOnly: boolean; children: (parts: TabParts) => ReactNode }) {
  const { t } = useTranslation();
  const save = useSaveSettings();
  const form = useForm<CompanyForm, unknown, CompanyValues>({ resolver: zodResolver(companySchema(t)), defaultValues: companyForm(data) });
  const busy = save.isPending;
  const locked = data.base_currency_locked;
  const currencies = useActiveCurrencies();
  const label = (key: string) => t(`settings.company.${key}`);

  // The first field the server refused takes focus once the fieldset is enabled again.
  const [focusNext, setFocusNext] = useState<Field | null>(null);
  useEffect(() => {
    if (!busy && focusNext) form.setFocus(focusNext);
  }, [busy, focusNext, form]);

  const submit = form.handleSubmit((values) => {
    setFocusNext(null);
    save.mutate(values, {
      onSuccess: ({ data: saved }) => {
        form.reset(companyForm(saved));
        toast.show({ message: t('settings.saved') });
      },
      onError: (error) => {
        // V-09 after the tab opened: the currency goes back to the stored one (it cannot have moved, and
        // the select is now locked), the line shows on it, and the settings are read again.
        if (error instanceof ApiError && error.code === 'base_currency_locked') form.setValue('company.base_currency_code', data.company.base_currency_code);
        const refused = Object.entries(refusalsOf(error)) as [Field, string][];
        for (const [name, message] of refused) form.setError(name, { type: 'server', message });
        setFocusNext(refused[0]?.[0] ?? null);
      },
    });
  });

  const invalid = Object.keys(form.formState.errors).length > 0;
  // A refusal with no field of this tab (a 423, 429, offline or 500) shows at the top.
  const message = invalid ? (
    <FailureAlert error={null}>{t('settings.summary')}</FailureAlert>
  ) : (
    save.error && Object.keys(refusalsOf(save.error)).length === 0 && <FailureAlert error={save.error} />
  );

  const text = (name: Field, key: string, { ltr = false, type = 'text', required = false, autoComplete }: { ltr?: boolean; type?: string; required?: boolean; autoComplete?: string } = {}) => (
    <FormField name={name} label={label(key)} required={required}>
      {(props) => (
        <Input.Root hasError={props['aria-invalid']}>
          <Input.Wrapper>
            <Input.Input {...props} {...form.register(name)} type={type} dir={ltr ? 'ltr' : undefined} autoComplete={autoComplete} />
          </Input.Wrapper>
        </Input.Root>
      )}
    </FormField>
  );

  const area = (name: Field, key: string) => (
    <FormField name={name} label={label(key)}>
      {(props) => <Textarea.Root simple {...props} {...form.register(name)} rows={3} hasError={props['aria-invalid']} />}
    </FormField>
  );

  // The stored code stays a choice while the list loads, or if it fails (the select then offers it alone).
  const stored = data.company.base_currency_code;
  const options: [string, string][] = (currencies.data ?? []).map((c) => [c.code, `${c.code} — ${c.name_ar}`]);
  if (!options.some(([code]) => code === stored)) options.unshift([stored, stored]);

  const body = (
    <FormProvider {...form}>
      <fieldset disabled={busy || readOnly} className='contents'>
        <FormSection title={label('identity')}>
          {text('company.name', 'name', { required: true, autoComplete: 'organization' })}
          <div className='grid gap-4 sm:grid-cols-2'>
            {text('company.legal_name', 'legalName')}
            {text('company.tax_number', 'taxNumber', { ltr: true })}
          </div>
          {/* Shown as text: they are fixed at registration (part 2). */}
          <FormFacts
            facts={[
              { label: label('country'), value: data.company.country_code, ltr: true },
              { label: label('timezone'), value: data.company.timezone, ltr: true },
            ]}
          />
          <FormField name='company.base_currency_code' label={label('baseCurrency')} required hint={locked ? label('currencyLocked') : currencies.isError ? label('currenciesFailed') : undefined}>
            {({ required, ...field }) => (
              <Controller
                control={form.control}
                name='company.base_currency_code'
                render={({ field: { ref, value, onChange, onBlur } }) => (
                  <Select.Root value={value} onValueChange={onChange} disabled={locked || busy || readOnly} hasError={field['aria-invalid']}>
                    <Select.Trigger {...field} ref={ref} onBlur={onBlur} aria-required={required}>
                      <Select.Value />
                    </Select.Trigger>
                    <Select.Content>
                      {options.map(([code, name]) => (
                        <Select.Item key={code} value={code}>
                          {name}
                        </Select.Item>
                      ))}
                    </Select.Content>
                  </Select.Root>
                )}
              />
            )}
          </FormField>
          {currencies.isError && !locked && (
            <div>
              <Button.Root type='button' variant='neutral' mode='stroke' size='xsmall' onClick={() => void currencies.refetch()} disabled={currencies.isFetching} aria-busy={currencies.isFetching}>
                {t('state.retry')}
              </Button.Root>
            </div>
          )}
        </FormSection>
        <FormSection title={label('contact')}>
          {area('settings.company_address', 'address')}
          <div className='grid gap-4 sm:grid-cols-2'>
            {text('settings.company_phone', 'phone', { ltr: true, type: 'tel', autoComplete: 'tel' })}
            {text('settings.company_email', 'email', { ltr: true, type: 'email', autoComplete: 'email' })}
          </div>
        </FormSection>
        <FormSection title={label('printing')} line={label('printingLine')}>
          <LogoField url={data.settings.logo_url || null} company={data.company.name} readOnly={readOnly} />
          {area('settings.invoice_footer', 'invoiceFooter')}
        </FormSection>
      </fieldset>
    </FormProvider>
  );

  return children({
    body,
    message,
    save: readOnly ? undefined : (
      <Button.Root type='submit' variant='primary' mode='filled' size='small' disabled={busy} aria-busy={busy} aria-keyshortcuts='Control+S'>
        {busy ? t('settings.saving') : t('settings.save')}
      </Button.Root>
    ),
    onSubmit: (event) => {
      if (readOnly) event.preventDefault();
      else void submit(event);
    },
  });
}

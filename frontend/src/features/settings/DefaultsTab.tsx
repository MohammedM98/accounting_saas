import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useState, type ReactNode } from 'react';
import { Controller, FormProvider, useForm, type FieldPath } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { FormField } from '@/components/shared/form-field';
import { FormFacts, FormSection } from '@/components/shared/layout/form-page';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import * as LinkButton from '@/components/ui/link-button';
import * as Select from '@/components/ui/select';
import * as Switch from '@/components/ui/switch';
import { FailureAlert } from '@/features/auth/failure';
import { useActiveBranches } from '@/features/branches/api';
import { useCan, useMe } from '@/lib/permissions';
import { fieldRefusals, useSaveSettings, type Settings } from './api';
import type { TabParts } from './CompanyTab';
import { defaultsForm, defaultsSchema, type DefaultsValues } from './schema';

// The defaults tab of S1-12 (part 1, item 6): the default branch as text with its link to S1-11 (it
// moves only there, screens S1, point 15), the first month of the fiscal year and "إلزام التحقق
// الثنائي". The two tax pickers show from PK-06 on (PK-06-P4-05); until then `PUT` refuses their keys
// (decision 69), so this tab sends the two others only. Turning the switch on without two-factor of
// one's own is refused by the server on the switch (decision 70); the hint says so beforehand.

type Field = FieldPath<DefaultsValues>;
const FIELDS: Field[] = ['settings.fiscal_year_start_month', 'settings.require_two_factor'];

export function DefaultsTab({ data, readOnly, children }: { data: Settings; readOnly: boolean; children: (parts: TabParts) => ReactNode }) {
  const { t } = useTranslation();
  const { data: me } = useMe();
  const can = useCan();
  const branches = useActiveBranches();
  const save = useSaveSettings();
  const form = useForm<DefaultsValues>({ resolver: zodResolver(defaultsSchema), defaultValues: defaultsForm(data) });
  const busy = save.isPending;
  const label = (key: string) => t(`settings.defaults.${key}`);
  const months = t('date.months', { returnObjects: true }) as string[];

  const [focusNext, setFocusNext] = useState<Field | null>(null);
  useEffect(() => {
    if (!busy && focusNext) form.setFocus(focusNext);
  }, [busy, focusNext, form]);

  const submit = form.handleSubmit((values) => {
    setFocusNext(null);
    save.mutate(values, {
      onSuccess: ({ data: saved }) => {
        form.reset(defaultsForm(saved));
        toast.show({ message: t('settings.saved') });
      },
      onError: (error) => {
        const refused = Object.entries(fieldRefusals(error, FIELDS)) as [Field, string][];
        for (const [name, message] of refused) form.setError(name, { type: 'server', message });
        setFocusNext(refused[0]?.[0] ?? null);
      },
    });
  });

  const invalid = Object.keys(form.formState.errors).length > 0;
  const message = invalid ? (
    <FailureAlert error={null}>{t('settings.summary')}</FailureAlert>
  ) : (
    save.error && Object.keys(fieldRefusals(save.error, FIELDS)).length === 0 && <FailureAlert error={save.error} />
  );

  const branch = branches.data?.find((row) => row.id === data.settings.default_branch_id);
  // While the list loads, nothing; a failed read says so, never "no branch".
  const branchText = branches.isPending ? '' : branches.isError ? label('branchError') : '—';
  const locked = busy || readOnly;

  const body = (
    <FormProvider {...form}>
      <fieldset disabled={locked} className='contents'>
        <FormSection title={label('company')}>
          {/* Moved only by "جعله الافتراضي" in S1-11 (screens S1, point 15). */}
          <FormFacts
            facts={[
              {
                label: label('branch'),
                value: !branch ? (
                  branchText
                ) : can('branches.manage') ? (
                  <LinkButton.Root variant='black' size='medium' underline asChild>
                    <Link to='/branches'>{branch.name}</Link>
                  </LinkButton.Root>
                ) : (
                  branch.name
                ),
              },
            ]}
          />
          <FormField name='settings.fiscal_year_start_month' label={label('firstMonth')} required hint={label('firstMonthHint')}>
            {({ required, ...field }) => (
              <Controller
                control={form.control}
                name='settings.fiscal_year_start_month'
                render={({ field: { ref, value, onChange, onBlur } }) => (
                  <Select.Root value={String(value)} onValueChange={(month) => onChange(Number(month))} disabled={locked} hasError={field['aria-invalid']}>
                    <Select.Trigger {...field} ref={ref} onBlur={onBlur} aria-required={required} className='sm:max-w-64'>
                      <Select.Value />
                    </Select.Trigger>
                    <Select.Content>
                      {months.map((name, index) => (
                        <Select.Item key={name} value={String(index + 1)}>
                          {name}
                        </Select.Item>
                      ))}
                    </Select.Content>
                  </Select.Root>
                )}
              />
            )}
          </FormField>
        </FormSection>
        <FormSection title={label('security')}>
          <FormField
            name='settings.require_two_factor'
            label={label('requireTwoFactor')}
            hint={
              me?.user.two_factor_enabled ? (
                label('requireHint')
              ) : (
                <span>
                  {label('ownFirst')}{' '}
                  <LinkButton.Root variant='black' size='small' underline asChild>
                    <Link to='/account/two-factor'>{label('ownLink')}</Link>
                  </LinkButton.Root>
                </span>
              )
            }
          >
            {(field) => (
              <Controller
                control={form.control}
                name='settings.require_two_factor'
                render={({ field: { ref, value, onChange, onBlur } }) => <Switch.Root {...field} ref={ref} checked={value} onCheckedChange={onChange} onBlur={onBlur} disabled={locked} />}
              />
            )}
          </FormField>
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

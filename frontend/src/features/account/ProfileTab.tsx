import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useState } from 'react';
import { FormProvider, useForm } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { FormField } from '@/components/shared/form-field';
import { FormSection } from '@/components/shared/layout/form-page';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import * as Input from '@/components/ui/input';
import * as Label from '@/components/ui/label';
import { ApiError } from '@/lib/api';
import type { Me } from '@/lib/permissions';
import { FailureAlert } from '../auth/failure';
import { useSaveProfile } from './api';
import { profileSchema, type ProfileForm, type ProfileValues } from './schema';
import type { TabParts } from './Page';

// The profile tab of S1-07: the name and the phone, which the user changes, and the email and the
// default branch, shown as text (screens S1, point 8; decision 57). In a read-only company "حفظ" is
// hidden and the fields are locked, because `PUT /api/v1/me` answers 423 (V-33, part 4).

const FIELDS = ['name', 'phone'] as const;

export function useProfileTab(me: Me): TabParts {
  const { t } = useTranslation();
  const save = useSaveProfile();
  const form = useForm<ProfileForm, unknown, ProfileValues>({
    resolver: zodResolver(profileSchema(t)),
    defaultValues: { name: me.user.name, phone: me.user.phone ?? '' },
  });
  const readOnly = me.read_only;
  const busy = save.isPending;

  // The first field the server refused takes focus once the fieldset is enabled again.
  const [focusNext, setFocusNext] = useState<(typeof FIELDS)[number] | null>(null);
  useEffect(() => {
    if (!busy && focusNext) form.setFocus(focusNext);
  }, [busy, focusNext, form]);

  const submit = form.handleSubmit((values) => {
    setFocusNext(null);
    save.mutate(values, {
      onSuccess: ({ data: user }) => {
        form.reset({ name: user.name, phone: user.phone ?? '' });
        // The fieldset was disabled while saving: the focus goes back to the first field.
        setFocusNext('name');
        toast.show({ message: t('account.profile.saved') });
      },
      onError: (error) => {
        if (!(error instanceof ApiError && error.status === 422)) return;
        const refused = FIELDS.filter((name) => error.errors[name]?.[0]);
        for (const name of refused) form.setError(name, { type: 'server', message: error.errors[name]?.[0] });
        setFocusNext(refused[0] ?? null);
      },
    });
  });

  const failure = save.error;
  // A field in error (the browser's check or a 422) adds a short summary here (S1 section 1.2).
  const invalid = Object.keys(form.formState.errors).length > 0;
  const message = invalid ? (
    <FailureAlert error={null}>{t('account.summary')}</FailureAlert>
  ) : (
    // A 422 with no field of this tab, a 423, 429, offline or 500.
    failure && <FailureAlert error={failure} />
  );

  const body = (
    <FormProvider {...form}>
      <fieldset disabled={busy || readOnly} className='contents'>
        <FormSection title={t('account.profile.section')}>
          <FormField name='name' label={t('account.profile.name')} required>
            {(props) => (
              <Input.Root hasError={props['aria-invalid']}>
                <Input.Wrapper>
                  <Input.Input {...props} {...form.register('name')} type='text' autoComplete='name' />
                </Input.Wrapper>
              </Input.Root>
            )}
          </FormField>
          <FormField name='phone' label={t('account.profile.phone')}>
            {(props) => (
              <Input.Root hasError={props['aria-invalid']}>
                <Input.Wrapper>
                  <Input.Input {...props} {...form.register('phone')} type='tel' dir='ltr' autoComplete='tel' />
                </Input.Wrapper>
              </Input.Root>
            )}
          </FormField>
        </FormSection>
      </fieldset>
      <FormSection title={t('account.profile.account')} line={t('account.profile.accountLine')}>
        {/* Shown as text, not as fields: the user does not change them here (part 1). */}
        <dl className='flex flex-col gap-4'>
          <div className='flex flex-col gap-1'>
            <Label.Root asChild>
              <dt>{t('account.profile.email')}</dt>
            </Label.Root>
            <dd dir='ltr'>{me.user.email}</dd>
          </div>
          {/* The platform owner has no company, so no branch. */}
          {!me.user.is_platform_owner && (
            <div className='flex flex-col gap-1'>
              <Label.Root asChild>
                <dt>{t('account.profile.branch')}</dt>
              </Label.Root>
              <dd>{me.user.branch?.name ?? t('account.profile.noBranch')}</dd>
            </div>
          )}
        </dl>
      </FormSection>
    </FormProvider>
  );

  return {
    body,
    message,
    save: readOnly ? undefined : (
      <Button.Root type='submit' variant='primary' mode='filled' size='small' disabled={busy} aria-busy={busy}>
        {busy ? t('account.profile.saving') : t('account.profile.save')}
      </Button.Root>
    ),
    onSubmit: (event) => {
      if (readOnly) event.preventDefault();
      else void submit(event);
    },
  };
}

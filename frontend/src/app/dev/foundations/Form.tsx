import { RiErrorWarningLine } from '@remixicon/react';
import { useTranslation } from 'react-i18next';
import { FormPage, FormSection } from '@/components/shared/layout/form-page';
import { StateBlock } from '@/components/shared/state-block';
import * as Alert from '@/components/ui/alert';
import * as Button from '@/components/ui/button';
import * as LinkButton from '@/components/ui/link-button';
import { formatMoment } from '@/lib/date';
import { filterLists, roles, userRecord } from '@/test/mocks/foundations';
import { DevFrame, DevHeader, useDevState } from './frame';
import { ChoiceField, StatusWord, TextField } from './parts';

// `/dev/foundations/form` (PK-00-P4-10): FormPage filled with the user form (S1-09, the pattern of
// every simple form), in each of its states. "فارغة" is the new user; "فشل الحفظ" is a `422` kept
// beside its field with the summary at the top and every typed value kept.

const STATES = ['data', 'empty', 'loading', 'error', 'saving', 'failed', 'readOnly'] as const;

export function FormFoundation() {
  const [state, picker] = useDevState(STATES);
  return (
    <DevFrame>
      {picker}
      <FormBody key={state} state={state} />
    </DevFrame>
  );
}

function FormBody({ state }: { state: (typeof STATES)[number] }) {
  const { t } = useTranslation();
  const f = (key: string) => t(`dev.foundations.form.${key}`);
  const fresh = state === 'empty';
  const readOnly = state === 'readOnly';
  const saving = state === 'saving';
  const failed = state === 'failed';
  const user = fresh ? null : userRecord;

  if (state === 'loading' || state === 'error') {
    return (
      <div className='flex flex-col gap-4'>
        <DevHeader title={f('editTitle')} />
        {state === 'loading' ? <StateBlock state='loading' shape='form' /> : <StateBlock state='error' message={f('loadError')} onRetry={() => {}} />}
      </div>
    );
  }

  return (
    <FormPage
      header={<DevHeader title={fresh ? f('newTitle') : userRecord.name} line={fresh ? undefined : f('line')} />}
      main={
        !readOnly && (
          <Button.Root type='submit' variant='primary' mode='filled' size='small' disabled={saving} aria-busy={saving}>
            {saving ? f('saving') : f('save')}
          </Button.Root>
        )
      }
      actions={
        <Button.Root type='button' variant='neutral' mode='stroke' size='small'>
          {readOnly ? f('back') : f('cancel')}
        </Button.Root>
      }
      message={
        failed ? (
          <Alert.Root role='alert' variant='lighter' status='error' size='small'>
            <Alert.Icon as={RiErrorWarningLine} />
            {f('summary')}
          </Alert.Root>
        ) : (
          readOnly && (
            <Alert.Root variant='lighter' status='information' size='small'>
              {f('readOnly')}
            </Alert.Root>
          )
        )
      }
      onSubmit={(event) => event.preventDefault()}
    >
      <fieldset disabled={saving || readOnly} className='contents'>
        <FormSection title={f('details')}>
          <TextField id='dev-user-name' label={f('name')} defaultValue={user?.name} />
          <TextField id='dev-user-email' label={f('email')} type='email' ltr defaultValue={failed ? 'salma@alrayan' : user?.email} error={failed ? f('emailError') : undefined} />
          <TextField id='dev-user-phone' label={f('phone')} type='tel' ltr defaultValue={user?.phone} />
        </FormSection>
        <FormSection title={f('access')}>
          <ChoiceField
            id='dev-user-role'
            label={f('role')}
            defaultValue={String(user?.role_id ?? 4)}
            options={roles.map((role): [string, string] => [String(role.id), role.name])}
            hint={f('roleHint')}
          />
          <ChoiceField id='dev-user-branch' label={f('branch')} defaultValue='1' options={filterLists.branches.map((b): [string, string] => [String(b.id), b.name])} />
        </FormSection>
        <FormSection title={f('password')} line={fresh ? undefined : f('passwordLine')}>
          {fresh || failed ? (
            <>
              <TextField id='dev-user-password' label={f('newPassword')} type='password' ltr hint={f('passwordHint')} />
              <TextField id='dev-user-password-confirm' label={f('confirmPassword')} type='password' ltr />
            </>
          ) : (
            <div>
              <Button.Root type='button' variant='neutral' mode='stroke' size='small'>
                {f('setPassword')}
              </Button.Root>
            </div>
          )}
        </FormSection>
        {user && (
          <FormSection title={f('security')}>
            <dl className='flex flex-col divide-y divide-stroke-soft-200'>
              <div className='flex flex-wrap items-center justify-between gap-3 py-3'>
                <dt className='text-paragraph-sm text-text-sub-600'>{f('status')}</dt>
                <dd className='flex items-center gap-3'>
                  <StatusWord status='active' label={f('active')} />
                  {!readOnly && (
                    <LinkButton.Root type='button' variant='error' size='medium'>
                      {f('deactivate')}
                    </LinkButton.Root>
                  )}
                </dd>
              </div>
              <div className='flex flex-wrap items-center justify-between gap-3 py-3'>
                <dt className='text-paragraph-sm text-text-sub-600'>{f('twoFactor')}</dt>
                <dd>
                  <StatusWord status='inactive' label={f('twoFactorOff')} />
                </dd>
              </div>
              <div className='flex flex-wrap items-center justify-between gap-3 py-3'>
                <dt className='text-paragraph-sm text-text-sub-600'>{f('lastLogin')}</dt>
                <dd dir='ltr' className='num text-paragraph-sm text-text-strong-950'>
                  {formatMoment(user.last_login_at)}
                </dd>
              </div>
            </dl>
          </FormSection>
        )}
      </fieldset>
    </FormPage>
  );
}

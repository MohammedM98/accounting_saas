import { RiArrowRightLine, RiErrorWarningLine } from '@remixicon/react';
import { useTranslation } from 'react-i18next';
import { useNavigate, useParams, useSearchParams } from 'react-router';
import { FormSection } from '@/components/shared/layout/form-page';
import { SettingsPage } from '@/components/shared/layout/settings-page';
import { StateBlock } from '@/components/shared/state-block';
import * as Alert from '@/components/ui/alert';
import * as Button from '@/components/ui/button';
import * as LinkButton from '@/components/ui/link-button';
import * as Table from '@/components/ui/table';
import { companySettings } from '@/test/mocks/foundations';
import { DevFrame, DevHeader, useDevState } from './frame';
import { ChoiceField, TextField } from './parts';

// `/dev/foundations/settings/:tab` (PK-00-P4-10): SettingsPage filled with the company settings
// (S1-12). Each tab is its own address, and the state picker's `?state=` follows the tab.

const STATES = ['data', 'loading', 'error', 'saving', 'failed', 'readOnly'] as const;
const TABS = ['company', 'numbering', 'defaults'] as const;
type Tab = (typeof TABS)[number];

export function SettingsFoundation() {
  const { t } = useTranslation();
  const [state, picker] = useDevState(STATES);
  const { tab: asked } = useParams();
  const [params] = useSearchParams();
  const navigate = useNavigate();
  const tab: Tab = TABS.includes(asked as Tab) ? (asked as Tab) : 'company';
  const s = (key: string) => t(`dev.foundations.settings.${key}`);
  const readOnly = state === 'readOnly';
  const saving = state === 'saving';
  const failed = state === 'failed';
  const co = companySettings;

  const save = !readOnly && tab !== 'numbering' && state !== 'loading' && state !== 'error' && (
    <Button.Root type='submit' variant='primary' mode='filled' size='small' disabled={saving} aria-busy={saving}>
      {saving ? s('saving') : s('save')}
    </Button.Root>
  );

  const body =
    state === 'loading' ? (
      <StateBlock state='loading' shape='form' />
    ) : state === 'error' ? (
      <StateBlock state='error' message={s('loadError')} onRetry={() => {}} />
    ) : tab === 'company' ? (
      <fieldset disabled={saving || readOnly} className='contents'>
        <FormSection title={s('identity')}>
          <TextField id='dev-co-name' label={s('name')} defaultValue={co.name} error={failed ? s('nameError') : undefined} />
          <TextField id='dev-co-legal' label={s('legalName')} defaultValue={co.legal_name} />
          <TextField id='dev-co-tax' label={s('taxNumber')} ltr defaultValue={co.tax_number} />
          <ChoiceField id='dev-co-currency' label={s('baseCurrency')} defaultValue='ILS' options={[['ILS', s('ils')]]} disabled={co.base_currency_locked} hint={s('currencyLocked')} />
        </FormSection>
        <FormSection title={s('contact')}>
          <TextField id='dev-co-address' label={s('address')} defaultValue={co.address} />
          <TextField id='dev-co-phone' label={s('phone')} type='tel' ltr defaultValue={co.phone} />
          <TextField id='dev-co-email' label={s('email')} type='email' ltr defaultValue={co.email} />
        </FormSection>
      </fieldset>
    ) : tab === 'numbering' ? (
      <FormSection title={s('numbering')} line={s('numberingLine')}>
        <Table.Root aria-label={s('numbering')}>
          <Table.Header>
            <tr>
              <Table.Head>{s('docType')}</Table.Head>
              <Table.Head>{s('prefix')}</Table.Head>
              <Table.Head>{s('next')}</Table.Head>
            </tr>
          </Table.Header>
          <Table.Body>
            {co.numbering.map((row) => (
              <Table.Row key={row.key}>
                <Table.Cell className='h-11 border-b border-stroke-soft-200 text-paragraph-sm text-text-strong-950'>{s(`docs.${row.key}`)}</Table.Cell>
                <Table.Cell className='h-11 border-b border-stroke-soft-200 text-paragraph-sm'>
                  <span className='num'>{row.prefix}</span>
                </Table.Cell>
                <Table.Cell className='h-11 border-b border-stroke-soft-200 text-paragraph-sm'>
                  <span className='num'>{row.next}</span>
                </Table.Cell>
              </Table.Row>
            ))}
          </Table.Body>
        </Table.Root>
      </FormSection>
    ) : (
      <fieldset disabled={saving || readOnly} className='contents'>
        <FormSection title={s('defaults')}>
          <ChoiceField id='dev-co-month' label={s('firstMonth')} defaultValue='1' options={[['1', s('january')], ['4', s('april')]]} />
          <ChoiceField id='dev-co-2fa' label={s('requireTwoFactor')} defaultValue='no' options={[['no', s('no')], ['yes', s('yes')]]} />
        </FormSection>
      </fieldset>
    );

  return (
    <DevFrame>
      {picker}
      <SettingsPage
        header={<DevHeader title={s('title')} />}
        message={
          failed ? (
            <Alert.Root role='alert' variant='lighter' status='error' size='small'>
              <Alert.Icon as={RiErrorWarningLine} />
              {s('summary')}
            </Alert.Root>
          ) : (
            readOnly && (
              <Alert.Root variant='lighter' status='information' size='small'>
                {s('readOnly')}
              </Alert.Root>
            )
          )
        }
        label={s('tabs')}
        tabs={TABS.map((key) => ({ key, label: s(`tab.${key}`) }))}
        tab={tab}
        onTabChange={(next) => navigate({ pathname: `/dev/foundations/settings/${next}`, search: params.toString() }, { replace: true })}
        save={save || undefined}
        onSubmit={(event) => event.preventDefault()}
        footer={
          <LinkButton.Root type='button' variant='primary' size='medium'>
            {s('nextStep')}
            <LinkButton.Icon as={RiArrowRightLine} className='mirror-rtl' />
          </LinkButton.Root>
        }
      >
        {body}
      </SettingsPage>
    </DevFrame>
  );
}

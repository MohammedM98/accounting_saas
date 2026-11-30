import { RiAddLine, RiDownloadLine, RiInformationLine } from '@remixicon/react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { AuthPage } from '@/components/shared/layout/auth-page';
import { FormSection } from '@/components/shared/layout/form-page';
import { ListPage } from '@/components/shared/layout/list-page';
import { SettingsPage } from '@/components/shared/layout/settings-page';
import { StatsStrip } from '@/components/shared/layout/stats-strip';
import { TreePage } from '@/components/shared/layout/tree-page';
import * as Alert from '@/components/ui/alert';
import * as Button from '@/components/ui/button';
import * as LinkButton from '@/components/ui/link-button';
import { formatMoney } from '@/lib/money';
import { companyUsers, fiscalYear, importPreview, type ImportRow, type PeriodRow, type UserRow } from '@/test/mocks/flows';
import { accountTree, companySettings, type AccountNode } from '@/test/mocks/foundations';
import { DevHeader } from '../foundations/frame';
import { ChoiceField, PlaceholderTable, StatusWord, TextField, type PlaceholderColumn } from '../foundations/parts';
import { ltr, NextButton, NextStepLink, type FlowStep, type StepProps } from './flow';

// F2 New company setup (plan B11): register (S1-02), the company settings (S1-12), the chart of
// accounts (S2-01), the fiscal year (S2-04), the users (S1-08), then the opening balances (S5-02).
// Each page after the first leads on through its "الخطوة التالية" link, as the screen files say.

function useF2() {
  const { t } = useTranslation();
  return (key: string, options?: Record<string, unknown>) => t(`dev.flows.f2.${key}`, options ?? {});
}

function Register({ to }: StepProps) {
  const a = useF2();
  return (
    <AuthPage
      title={a('registerTitle')}
      line={a('registerLine')}
      footer={
        <LinkButton.Root variant='gray' size='medium'>
          {a('haveAccount')}
        </LinkButton.Root>
      }
    >
      <div className='flex flex-col gap-4'>
        <TextField id='flow-reg-company' label={a('companyName')} defaultValue={companySettings.name} />
        <TextField id='flow-reg-owner' label={a('ownerName')} defaultValue={companyUsers[0]?.name} />
        <TextField id='flow-reg-email' label={a('email')} type='email' ltr defaultValue={companySettings.email} />
        <TextField id='flow-reg-password' label={a('password')} type='password' ltr defaultValue='password-1' hint={a('passwordHint')} />
        <NextButton to={to('settings')} size='medium' className='w-full'>
          {a('create')}
        </NextButton>
      </div>
    </AuthPage>
  );
}

function Settings({ to }: StepProps) {
  const a = useF2();
  const { t } = useTranslation();
  const s = (key: string) => t(`dev.foundations.settings.${key}`);
  const co = companySettings;
  return (
    <SettingsPage
      header={<DevHeader title={s('title')} line={a('settingsLine')} />}
      label={s('tabs')}
      tabs={[{ key: 'company', label: s('tab.company') }]}
      tab='company'
      onTabChange={() => {}}
      onSubmit={(event) => event.preventDefault()}
      save={
        <Button.Root type='submit' variant='primary' mode='filled' size='small'>
          {s('save')}
        </Button.Root>
      }
      footer={<NextStepLink to={to('accounts')}>{a('toAccounts')}</NextStepLink>}
    >
      <FormSection title={s('identity')}>
        <TextField id='flow-co-name' label={s('name')} defaultValue={co.name} />
        <TextField id='flow-co-tax' label={s('taxNumber')} ltr defaultValue={co.tax_number} />
        <ChoiceField id='flow-co-currency' label={s('baseCurrency')} defaultValue='ILS' options={[['ILS', s('ils')]]} hint={a('currencyHint')} />
      </FormSection>
    </SettingsPage>
  );
}

const INDENT = ['', 'ps-0', 'ps-6', 'ps-12'] as const;

function Accounts({ to }: StepProps) {
  const a = useF2();
  const { t } = useTranslation();
  const r = (key: string) => t(`dev.foundations.tree.${key}`);
  const columns: PlaceholderColumn<AccountNode>[] = [
    {
      key: 'account',
      header: r('account'),
      type: 'status',
      width: '50%',
      value: (row) => (
        <span className={`flex items-center gap-2 ${INDENT[row.level] ?? ''}`}>
          <span className='num text-text-sub-600'>{row.code}</span>
          <bdi className={row.is_group ? 'text-label-sm text-text-strong-950' : 'text-text-strong-950'}>{row.name}</bdi>
        </span>
      ),
    },
    { key: 'type', header: r('type'), type: 'text', value: (row) => r(`types.${row.type}`) },
    { key: 'status', header: r('status'), type: 'status', value: (row) => <StatusWord status={row.is_active ? 'active' : 'inactive'} label={r(row.is_active ? 'active' : 'inactive')} /> },
  ];
  return (
    <TreePage
      header={
        <DevHeader
          title={r('title')}
          line={a('accountsLine')}
          actions={
            <Button.Root variant='primary' mode='filled' size='xsmall'>
              <Button.Icon as={RiAddLine} />
              {r('new')}
            </Button.Root>
          }
        />
      }
      tree={<PlaceholderTable caption={r('title')} columns={columns} rows={accountTree} />}
      footer={<NextStepLink to={to('fiscal-year')}>{a('toYear')}</NextStepLink>}
    />
  );
}

/** S2-04: the year's strip and its periods; `notice` is what the last action did. Shared with F6. */
export function Periods({ locked, notice, footer }: { locked: number; notice?: ReactNode; footer?: ReactNode }) {
  const { t } = useTranslation();
  const p = (key: string, options?: Record<string, unknown>) => t(`dev.flows.periods.${key}`, options ?? {});
  const year = fiscalYear(locked);
  const columns: PlaceholderColumn<PeriodRow>[] = [
    { key: 'number', header: p('number'), type: 'code', value: (row) => row.number },
    { key: 'name', header: p('name'), type: 'text', value: (row) => row.name },
    { key: 'start', header: p('start'), type: 'date', value: (row) => row.start_date },
    { key: 'end', header: p('end'), type: 'date', value: (row) => row.end_date },
    { key: 'status', header: p('status'), type: 'status', value: (row) => <StatusWord status={row.status} label={p(row.status)} /> },
    { key: 'drafts', header: p('drafts'), type: 'code', value: (row) => row.drafts_count },
  ];
  return (
    <ListPage
      header={
        <div className='flex flex-col gap-3'>
          <DevHeader
            title={p('title')}
            line={p('yearLine', { name: year.name })}
            actions={
              <Button.Root variant='primary' mode='filled' size='xsmall'>
                <Button.Icon as={RiAddLine} />
                {p('newYear')}
              </Button.Root>
            }
          />
          {notice}
        </div>
      }
      table={
        <div className='flex flex-col gap-4'>
          <PlaceholderTable
            caption={p('periods', { name: year.name })}
            columns={columns}
            rows={year.periods}
            rowEndHeader={p('action')}
            // V-06: one action per row, as the API allows it; the other rows have none.
            rowEnd={(row) =>
              row.can_lock || row.can_unlock ? (
                <Button.Root type='button' variant='neutral' mode='stroke' size='xsmall'>
                  {p(row.can_lock ? 'lock' : 'unlock')}
                </Button.Root>
              ) : null
            }
          />
          {footer}
        </div>
      }
    />
  );
}

function Year({ to }: StepProps) {
  const a = useF2();
  return <Periods locked={0} footer={<NextStepLink to={to('users')}>{a('toUsers')}</NextStepLink>} />;
}

function Users({ to }: StepProps) {
  const a = useF2();
  const { t } = useTranslation();
  const columns: PlaceholderColumn<UserRow>[] = [
    { key: 'name', header: a('userName'), type: 'text', value: (row) => row.name },
    { key: 'email', header: a('email'), type: 'code', value: (row) => row.email },
    { key: 'role', header: a('role'), type: 'text', value: (row) => row.role },
    { key: 'branch', header: a('branch'), type: 'text', value: (row) => row.branch },
    { key: 'status', header: a('status'), type: 'status', value: (row) => <StatusWord status={row.is_active ? 'active' : 'inactive'} label={t(`dev.foundations.status.${row.is_active ? 'active' : 'inactive'}`)} /> },
  ];
  return (
    <ListPage
      header={<DevHeader title={a('usersTitle')} line={a('usersLine')} />}
      actions={
        <Button.Root variant='primary' mode='filled' size='xsmall'>
          <Button.Icon as={RiAddLine} />
          {a('newUser')}
        </Button.Root>
      }
      table={
        <div className='flex flex-col gap-4'>
          <PlaceholderTable caption={a('usersTitle')} columns={columns} rows={companyUsers} />
          <div>
            <NextStepLink to={to('import')}>{a('toImport')}</NextStepLink>
          </div>
        </div>
      }
    />
  );
}

function Import() {
  const a = useF2();
  const [tab, setTab] = useState('check');
  const unit = a('unit');
  const x = importPreview;
  const columns: PlaceholderColumn<ImportRow>[] = [
    { key: 'row', header: a('row'), type: 'code', value: (row) => row.row },
    { key: 'account', header: a('account'), type: 'text', width: '30%', value: (row) => row.account },
    { key: 'partner', header: a('partner'), type: 'text', value: (row) => row.partner },
    { key: 'currency', header: a('currency'), type: 'code', value: (row) => row.currency },
    { key: 'debit', header: `${a('debit')} (${unit})`, type: 'money', value: (row) => row.debit },
    { key: 'credit', header: `${a('credit')} (${unit})`, type: 'money', value: (row) => row.credit },
  ];
  return (
    <SettingsPage
      header={
        <DevHeader
          title={a('importTitle')}
          actions={
            <Button.Root variant='neutral' mode='stroke' size='xsmall'>
              <Button.Icon as={RiDownloadLine} />
              {a('template')}
            </Button.Root>
          }
        />
      }
      label={a('importSteps')}
      tabs={[
        { key: 'file', label: a('stepFile') },
        { key: 'check', label: a('stepCheck') },
      ]}
      tab={tab}
      onTabChange={setTab}
      onSubmit={(event) => event.preventDefault()}
      save={
        tab === 'check' && (
          <Button.Root type='submit' variant='primary' mode='filled' size='small'>
            {a('importPost')}
          </Button.Root>
        )
      }
    >
      {tab === 'file' ? (
        <FormSection title={a('stepFile')}>
          <ChoiceField id='flow-import-year' label={a('year')} defaultValue='3' options={[['3', '2026']]} />
          <TextField id='flow-import-file' label={a('file')} ltr defaultValue={x.file} hint={a('fileHint')} />
        </FormSection>
      ) : (
        <>
          <Alert.Root variant='lighter' status='information' size='small'>
            <Alert.Icon as={RiInformationLine} />
            {a('checked', { file: ltr(x.file) })}
          </Alert.Root>
          <StatsStrip
            label={a('stepCheck')}
            figures={[
              { key: 'rows', label: a('rows'), value: x.rows_count },
              { key: 'debit', label: a('totalDebit'), value: formatMoney(x.total_debit, 2), unit },
              { key: 'credit', label: a('totalCredit'), value: formatMoney(x.total_credit, 2), unit },
              { key: 'state', label: a('state'), value: a(x.balanced ? 'balanced' : 'unbalanced') },
            ]}
          />
          <PlaceholderTable caption={a('stepCheck')} columns={columns} rows={x.rows} />
        </>
      )}
    </SettingsPage>
  );
}

export const f2: FlowStep[] = [
  { slug: 'register', code: 'S1-02', Page: Register, plain: true },
  { slug: 'settings', code: 'S1-12', Page: Settings },
  { slug: 'accounts', code: 'S2-01', Page: Accounts },
  { slug: 'fiscal-year', code: 'S2-04', Page: Year },
  { slug: 'users', code: 'S1-08', Page: Users },
  { slug: 'import', code: 'S5-02', Page: Import },
];

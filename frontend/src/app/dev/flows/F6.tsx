import { RiCheckboxCircleLine, RiPrinterLine } from '@remixicon/react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { DocumentFormPage } from '@/components/shared/layout/document-form-page';
import { DocumentViewPage, InfoGrid } from '@/components/shared/layout/document-view-page';
import { ReportPage } from '@/components/shared/layout/report-page';
import { StatsStrip, type StatFigure } from '@/components/shared/layout/stats-strip';
import * as Alert from '@/components/ui/alert';
import * as Button from '@/components/ui/button';
import * as Input from '@/components/ui/input';
import * as Label from '@/components/ui/label';
import * as LinkButton from '@/components/ui/link-button';
import { formatDate } from '@/lib/date';
import { formatMoney } from '@/lib/money';
import { trialBalance, type TrialRow } from '@/test/mocks/flows';
import { journalEntry, ledger, ledgerMeta, type EntryLine, type LedgerRow } from '@/test/mocks/foundations';
import { DevHeader } from '../foundations/frame';
import { PlaceholderTable, PlaceholderTotals, StatusWord, TextField, type PlaceholderColumn } from '../foundations/parts';
import { code, date } from './documents';
import { NextButton, StepButton, type FlowStep, type StepProps } from './flow';
import { Periods } from './F2';

// F6 Accounting and month end (plan B11): the journal entry (S2-06), posted (S2-07), its account's
// general ledger (S2-09), the trial balance (S4-03), then the period locked (S2-04).

function useF6() {
  const { t } = useTranslation();
  return (key: string, options?: Record<string, unknown>) => t(`dev.flows.f6.${key}`, options ?? {});
}

function useLineColumns(account: (row: EntryLine) => ReactNode): PlaceholderColumn<EntryLine>[] {
  const { t } = useTranslation();
  const c = (key: string) => t(`dev.foundations.entry.${key}`);
  return [
    { key: 'no', header: '#', type: 'code', value: (row) => String(row.id) },
    { key: 'account', header: c('account'), type: 'text', width: '22%', value: account },
    { key: 'description', header: c('description'), type: 'text', value: (row) => row.description },
    { key: 'currency', header: c('currency'), type: 'code', value: (row) => row.currency },
    { key: 'debit', header: c('debit'), type: 'money', value: (row) => row.debit },
    { key: 'credit', header: c('credit'), type: 'money', value: (row) => row.credit },
    { key: 'baseDebit', header: c('baseDebit'), type: 'money', value: (row) => row.base_debit },
    { key: 'baseCredit', header: c('baseCredit'), type: 'money', value: (row) => row.base_credit },
  ];
}

function EntryTotals() {
  const { t } = useTranslation();
  const c = (key: string) => t(`dev.foundations.entry.${key}`);
  return (
    <PlaceholderTotals
      label={c('totals')}
      rows={[
        [c('totalDebit'), journalEntry.total_debit],
        [c('totalCredit'), journalEntry.total_credit],
      ]}
      difference={{ label: c('difference'), value: '0.0000', zero: true }}
      unbalanced={c('unbalanced')}
    />
  );
}

function EntryForm({ to }: StepProps) {
  const a = useF6();
  const { t } = useTranslation();
  const c = (key: string) => t(`dev.foundations.entry.${key}`);
  const e = journalEntry;
  const columns = useLineColumns((row) => `${row.account.code} ${row.account.name}`);
  return (
    <DocumentFormPage
      header={
        <>
          <DevHeader title={c('title')} />
          <StatusWord status='draft' label={c('draft')} />
        </>
      }
      main={<NextButton to={to('entry')}>{a('post')}</NextButton>}
      actions={
        <Button.Root type='submit' variant='neutral' mode='stroke' size='small'>
          {a('saveDraft')}
        </Button.Root>
      }
      onSubmit={(event) => event.preventDefault()}
      fields={
        <>
          <TextField id='flow-entry-date' label={c('date')} ltr defaultValue={formatDate(e.entry_date)} />
          <TextField id='flow-entry-reference' label={c('reference')} ltr defaultValue={e.reference} />
          <TextField id='flow-entry-description' label={c('entryDescription')} defaultValue={e.description} className='col-span-full' />
        </>
      }
      lines={<PlaceholderTable caption={c('lines')} columns={columns} rows={e.lines} />}
      totals={<EntryTotals />}
    />
  );
}

function Entry({ to }: StepProps) {
  const { t } = useTranslation();
  const c = (key: string) => t(`dev.foundations.entry.${key}`);
  const e = journalEntry;
  // Each account opens its general ledger (S2-09); in the wireframe, the ledger of the cash box.
  const columns = useLineColumns((row) => (
    <LinkButton.Root asChild variant='primary' size='medium' underline>
      <Link to={to('ledger')}>
        <span className='num'>{row.account.code}</span> {row.account.name}
      </Link>
    </LinkButton.Root>
  ));
  return (
    <DocumentViewPage
      header={
        <>
          <DevHeader title={`${c('title')} ${e.number}`} />
          <StatusWord status='posted' label={c('posted')} />
        </>
      }
      onPrint={() => window.print()}
      info={
        <InfoGrid
          items={[
            { key: 'date', label: c('date'), value: date(e.entry_date) },
            { key: 'period', label: c('period'), value: e.period },
            { key: 'branch', label: c('branch'), value: e.branch },
            { key: 'reference', label: c('reference'), value: code(e.reference) },
            { key: 'description', label: c('entryDescription'), value: e.description, wide: true },
          ]}
        />
      }
      lines={<PlaceholderTable caption={c('lines')} columns={columns} rows={e.lines} />}
      totals={<EntryTotals />}
    />
  );
}

/** The report bar of every report, filled for March 2026 and read-only in the wireframe. */
function ReportBar({ id }: { id: string }) {
  const { t } = useTranslation();
  const r = (key: string) => t(`dev.foundations.report.${key}`);
  return (
    <>
      {(
        [
          ['from', '01/03/2026'],
          ['to', '31/03/2026'],
        ] as const
      ).map(([key, value]) => (
        <div key={key} className='flex flex-col gap-1 max-md:w-full'>
          <Label.Root htmlFor={`${id}-${key}`}>{r(key)}</Label.Root>
          <Input.Root size='small' className='md:w-28'>
            <Input.Wrapper>
              <Input.Input id={`${id}-${key}`} dir='ltr' defaultValue={value} inputMode='numeric' />
            </Input.Wrapper>
          </Input.Root>
        </div>
      ))}
    </>
  );
}

function Ledger({ to }: StepProps) {
  const a = useF6();
  const { t } = useTranslation();
  const r = (key: string) => t(`dev.foundations.report.${key}`);
  const unit = r('unit');
  const columns: PlaceholderColumn<LedgerRow>[] = [
    { key: 'date', header: r('col.date'), type: 'date', value: (row) => row.date },
    { key: 'number', header: r('col.number'), type: 'code', value: (row) => row.number },
    { key: 'description', header: r('col.description'), type: 'text', width: '34%', value: (row) => row.description },
    { key: 'debit', header: `${r('col.debit')} (${unit})`, type: 'money', value: (row) => row.debit },
    { key: 'credit', header: `${r('col.credit')} (${unit})`, type: 'money', value: (row) => row.credit },
    { key: 'balance', header: `${r('col.balance')} (${unit})`, type: 'money', value: (row) => row.balance },
  ];
  const s = ledgerMeta.stats;
  const figures: StatFigure[] = [
    { key: 'opening', label: r('opening'), value: formatMoney(s.opening.value, 2), unit },
    { key: 'debit', label: r('debit'), value: formatMoney(s.debit.value, 2), unit },
    { key: 'credit', label: r('credit'), value: formatMoney(s.credit.value, 2), unit },
    { key: 'closing', label: r('closing'), value: formatMoney(s.closing.value, 2), unit },
  ];
  return (
    <ReportPage
      header={
        <DevHeader
          title={r('title')}
          line={r('line')}
          actions={
            <>
              <Button.Root variant='neutral' mode='stroke' size='xsmall'>
                <Button.Icon as={RiPrinterLine} />
                {r('print')}
              </Button.Root>
              <StepButton to={to('trial-balance')} size='xsmall'>
                {a('trialBalance')}
              </StepButton>
            </>
          }
        />
      }
      filters={<ReportBar id='flow-ledger' />}
      onApply={() => {}}
      strip={<StatsStrip label={r('strip')} figures={figures} />}
      table={<PlaceholderTable caption={r('title')} columns={columns} rows={ledger} emphasis={(row) => row.kind !== 'line'} totals={{ label: r('totals'), values: ledgerMeta.totals }} />}
    />
  );
}

function TrialBalance({ to }: StepProps) {
  const a = useF6();
  const unit = a('unit');
  const tb = trialBalance;
  const money = (key: keyof typeof tb.totals): PlaceholderColumn<TrialRow> => ({ key, header: `${a(`tb.${key}`)} (${unit})`, type: 'money', value: (row) => row[key] });
  const columns: PlaceholderColumn<TrialRow>[] = [
    { key: 'code', header: a('tb.code'), type: 'code', value: (row) => row.code },
    { key: 'name', header: a('tb.name'), type: 'text', width: '20%', value: (row) => row.name },
    money('opening_debit'),
    money('opening_credit'),
    money('period_debit'),
    money('period_credit'),
    money('closing_debit'),
    money('closing_credit'),
  ];
  return (
    <ReportPage
      header={
        <DevHeader
          title={a('tbTitle')}
          line={a('tbLine')}
          actions={
            <>
              <Button.Root variant='neutral' mode='stroke' size='xsmall'>
                <Button.Icon as={RiPrinterLine} />
                {a('print')}
              </Button.Root>
              {/* For periods.lock, when the range is exactly one open period. */}
              <NextButton to={to('lock')} size='xsmall'>
                {a('lock')}
              </NextButton>
            </>
          }
        />
      }
      filters={<ReportBar id='flow-tb' />}
      onApply={() => {}}
      strip={
        <StatsStrip
          label={a('tbStrip')}
          figures={[
            { key: 'debit', label: a('tbDebit'), value: formatMoney(tb.totals.closing_debit, 2), unit },
            { key: 'credit', label: a('tbCredit'), value: formatMoney(tb.totals.closing_credit, 2), unit },
            { key: 'state', label: a('tbState'), value: a(tb.balanced ? 'balanced' : 'unbalanced') },
          ]}
        />
      }
      table={<PlaceholderTable caption={a('tbTitle')} columns={columns} rows={tb.rows} totals={{ label: a('totals'), values: tb.totals }} />}
    />
  );
}

function Locked() {
  const a = useF6();
  return (
    <Periods
      locked={3}
      notice={
        <Alert.Root variant='lighter' status='success' size='small'>
          <Alert.Icon as={RiCheckboxCircleLine} />
          {a('lockedNotice')}
        </Alert.Root>
      }
    />
  );
}

export const f6: FlowStep[] = [
  { slug: 'entry-form', code: 'S2-06', Page: EntryForm },
  { slug: 'entry', code: 'S2-07', Page: Entry },
  { slug: 'ledger', code: 'S2-09', Page: Ledger },
  { slug: 'trial-balance', code: 'S4-03', Page: TrialBalance },
  { slug: 'lock', code: 'S2-04', Page: Locked },
];

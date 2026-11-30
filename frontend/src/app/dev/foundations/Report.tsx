import { RiFileExcel2Line, RiFilePdf2Line, RiLockLine, RiPrinterLine } from '@remixicon/react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { ReportPage } from '@/components/shared/layout/report-page';
import { StatsStrip, StatsStripSkeleton, type StatFigure } from '@/components/shared/layout/stats-strip';
import { StateBlock } from '@/components/shared/state-block';
import * as Button from '@/components/ui/button';
import * as Input from '@/components/ui/input';
import * as Label from '@/components/ui/label';
import * as Select from '@/components/ui/select';
import { formatMoney } from '@/lib/money';
import { filterLists, ledger, ledgerMeta, type LedgerRow } from '@/test/mocks/foundations';
import { DevFrame, DevHeader, useDevState } from './frame';
import { PlaceholderTable, type PlaceholderColumn } from './parts';

// `/dev/foundations/report` (PK-00-P4-09): ReportPage filled with a general-ledger placeholder
// (S2-09), with the report bar every report copies. A report is read-only: it has no read-only state.

const STATES = ['data', 'loading', 'empty', 'error'] as const;

function Field({ id, label, children }: { id: string; label: string; children: ReactNode }) {
  return (
    <div className='flex flex-col gap-1 max-md:w-full'>
      <Label.Root htmlFor={id}>{label}</Label.Root>
      {children}
    </div>
  );
}

type Controlled = { value: string; onChange: (value: string) => void };

function Choice({ id, value, onChange, options, disabled, width = 'md:w-44' }: Controlled & { id: string; options: [string, string][]; disabled?: boolean; width?: string }) {
  return (
    <Select.Root value={value} onValueChange={onChange} size='small' disabled={disabled}>
      <Select.Trigger id={id} className={width}>
        <Select.Value />
      </Select.Trigger>
      <Select.Content>
        {options.map(([key, label]) => (
          <Select.Item key={key} value={key}>
            {label}
          </Select.Item>
        ))}
      </Select.Content>
    </Select.Root>
  );
}

function DateField({ id, value, onChange }: Controlled & { id: string }) {
  return (
    <Input.Root size='small' className='md:w-28'>
      <Input.Wrapper>
        <Input.Input id={id} dir='ltr' value={value} onChange={(event) => onChange(event.target.value)} inputMode='numeric' />
      </Input.Wrapper>
    </Input.Root>
  );
}

export function ReportFoundation() {
  const { t } = useTranslation();
  const [state, picker] = useDevState(STATES);
  // The bar's choices, held by the page: ReportPage moves the fields between the bar and the sheet.
  const [bar, setBar] = useState({ from: '01/03/2026', to: '31/03/2026', quick: 'month', branch: 'all', costCenter: 'all', account: '1101' });
  const field = (name: keyof typeof bar) => ({ value: bar[name], onChange: (value: string) => setBar((current) => ({ ...current, [name]: value })) });
  const r = (key: string) => t(`dev.foundations.report.${key}`);
  const unit = r('unit');

  const columns: PlaceholderColumn<LedgerRow>[] = [
    { key: 'date', header: r('col.date'), type: 'date', value: (row) => row.date },
    { key: 'number', header: r('col.number'), type: 'code', value: (row) => row.number },
    {
      key: 'description',
      header: r('col.description'),
      type: 'text',
      width: '34%',
      value: (row) =>
        row.locked ? (
          <span className='inline-flex items-center gap-1.5'>
            {row.description}
            <RiLockLine className='size-4 text-text-soft-400' aria-label={r('locked')} />
          </span>
        ) : (
          row.description
        ),
    },
    { key: 'debit', header: `${r('col.debit')} (${unit})`, type: 'money', value: (row) => row.debit },
    { key: 'credit', header: `${r('col.credit')} (${unit})`, type: 'money', value: (row) => row.credit },
    { key: 'balance', header: `${r('col.balance')} (${unit})`, type: 'money', value: (row) => row.balance },
  ];

  const s = ledgerMeta.stats;
  const side = (value: 'debit' | 'credit') => r(value === 'debit' ? 'debitSide' : 'creditSide');
  const figures: StatFigure[] = [
    { key: 'opening', label: r('opening'), value: formatMoney(s.opening.value, 2), unit, note: side(s.opening.side) },
    { key: 'debit', label: r('debit'), value: formatMoney(s.debit.value, 2), unit, comparison: { change: s.debit.change, tone: 'neutral' } },
    { key: 'credit', label: r('credit'), value: formatMoney(s.credit.value, 2), unit, comparison: { change: s.credit.change, tone: 'neutral' } },
    { key: 'closing', label: r('closing'), value: formatMoney(s.closing.value, 2), unit, note: side(s.closing.side) },
  ];

  const table =
    state === 'loading' ? (
      <StateBlock state='loading' shape='report' />
    ) : state === 'error' ? (
      <StateBlock state='error' message={r('error')} onRetry={() => {}} />
    ) : state === 'empty' ? (
      <StateBlock
        state='empty'
        text={r('empty')}
        action={
          <Button.Root variant='neutral' mode='stroke' size='small'>
            {r('emptyAction')}
          </Button.Root>
        }
      />
    ) : (
      <PlaceholderTable
        caption={r('title')}
        columns={columns}
        rows={ledger}
        emphasis={(row) => row.kind !== 'line'}
        totals={{ label: r('totals'), values: ledgerMeta.totals }}
      />
    );

  return (
    <DevFrame>
      {picker}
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
                <Button.Root variant='neutral' mode='stroke' size='xsmall'>
                  <Button.Icon as={RiFileExcel2Line} />
                  {r('excel')}
                </Button.Root>
                <Button.Root variant='neutral' mode='stroke' size='xsmall'>
                  <Button.Icon as={RiFilePdf2Line} />
                  {r('pdf')}
                </Button.Root>
              </>
            }
          />
        }
        filters={
          <>
            <Field id='dev-report-from' label={r('from')}>
              <DateField id='dev-report-from' {...field('from')} />
            </Field>
            <Field id='dev-report-to' label={r('to')}>
              <DateField id='dev-report-to' {...field('to')} />
            </Field>
            <Field id='dev-report-quick' label={r('quick')}>
              <Choice id='dev-report-quick' {...field('quick')} width='md:w-40' options={[['month', r('thisMonth')], ['period', r('thisPeriod')], ['year', r('thisYear')]]} />
            </Field>
            <Field id='dev-report-branch' label={r('branch')}>
              <Choice id='dev-report-branch' {...field('branch')} width='md:w-36' options={[['all', r('allBranches')], ...filterLists.branches.map((b): [string, string] => [String(b.id), b.name])]} />
            </Field>
            <Field id='dev-report-cost-center' label={r('costCenter')}>
              <Choice id='dev-report-cost-center' {...field('costCenter')} width='md:w-36' options={[['all', r('allCostCenters')], ...filterLists.costCenters.map((c): [string, string] => [String(c.id), c.name])]} />
            </Field>
            <Field id='dev-report-currency' label={r('currency')}>
              <Choice id='dev-report-currency' value='base' onChange={() => {}} width='md:w-32' disabled options={[['base', r('baseCurrency')]]} />
            </Field>
            <Field id='dev-report-account' label={r('account')}>
              <Choice id='dev-report-account' {...field('account')} width='md:w-44' options={filterLists.accounts.map((a): [string, string] => [a.code, `${a.code} ${a.name}`])} />
            </Field>
          </>
        }
        // The placeholder has nothing to run: the bar's choices go to the report's query in PK-05.
        onApply={() => {}}
        strip={state === 'loading' ? <StatsStripSkeleton /> : state === 'data' && <StatsStrip label={r('strip')} figures={figures} />}
        table={table}
      />
    </DevFrame>
  );
}

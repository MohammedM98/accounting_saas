import { RiAddLine, RiDeleteBinLine, RiDownloadLine, RiEyeLine, RiHistoryLine, RiPrinterLine, RiArrowGoBackLine } from '@remixicon/react';
import { useEffect, useMemo, useState, type ReactNode } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import i18n from 'i18next';
import { FormProvider, useForm } from 'react-hook-form';
import { Trans, useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { DataTable, type BulkAction, type Column } from '@/components/shared/data-table/data-table';
import { DateInput } from '@/components/shared/date-input';
import { EntityPicker } from '@/components/shared/entity-picker';
import { FilterBar, type FilterField } from '@/components/shared/filter-bar';
import { FormField, type FieldControl } from '@/components/shared/form-field';
import { LinesEditor, type LineColumn } from '@/components/shared/lines-editor';
import { MoneyInput } from '@/components/shared/money-input';
import { PageHeader } from '@/components/shared/page-header';
import { PrintLayout } from '@/components/shared/print-layout';
import { StateBlock, type SkeletonShape } from '@/components/shared/state-block';
import { STATUS_STATES, StatusBadge, type StatusKind } from '@/components/shared/status-badge';
import { toast, type ToastTone } from '@/components/shared/toast';
import { TotalsPanel, type TotalsRow } from '@/components/shared/totals-panel';
import * as Button from '@/components/ui/button';
import * as Input from '@/components/ui/input';
import * as Table from '@/components/ui/table';
import { formatDate } from '@/lib/date';
import { formatMoney, type Money } from '@/lib/money';
import { meQueryKey } from '@/lib/permissions';
import { pickerAccounts, pickerPartners, type PickerAccount, type PickerPartner } from '@/test/mocks/pickers';
import { journalEntry } from '@/test/mocks/foundations';
import { settingsAnswer } from '@/test/mocks/settings';
import type { SalesInvoice } from '@/test/mocks/tables';
import { cn } from '@/utils/cn';

// /dev/components (ui-prompts UI-4): each shared component in every state, with Arabic data. Each
// step of PK-00-P4-13 to P4-19 adds its components here; after P4-19 it shows all 14.
// `?print=one` or `?print=three` shows one PrintLayout alone, as a document's print route will.

function Section({ name, children }: { name: string; children: ReactNode }) {
  return (
    <section
      data-testid={`shared-${name}`}
      aria-labelledby={`shared-${name}-title`}
      className='flex min-w-0 flex-col gap-5 rounded-20 bg-bg-white-0 p-5 shadow-regular-xs ring-1 ring-inset ring-stroke-soft-200'
    >
      <h2 id={`shared-${name}-title`} dir='ltr' className='self-start font-mono text-label-sm text-text-sub-600'>
        {name}
      </h2>
      {children}
    </section>
  );
}

/** One example inside a section, under a hairline. */
function Example({ children }: { children: ReactNode }) {
  return <div className='border-t border-stroke-soft-200 pt-5 first-of-type:border-t-0 first-of-type:pt-0'>{children}</div>;
}

// The whole of a screen's table: a column list and a data source (ui-prompts UI-4). The test of
// PK-00-P4-15 counts the lines between the two marks.
// example:start
const invoiceColumns: Column<SalesInvoice>[] = [
  { key: 'number', header: 'dev.components.table.columns.number', type: 'code', sortable: true },
  { key: 'invoice_date', header: 'dev.components.table.columns.date', type: 'date', sortable: true },
  { key: 'partner.name', header: 'dev.components.table.columns.customer', type: 'text', width: 'fill' },
  { key: 'total', header: 'dev.components.table.columns.total', type: 'money', currency: 'base', sortable: true },
  { key: 'status', header: 'dev.components.table.columns.status', type: 'status', status: 'invoice' },
];

export function DataTableExample() {
  return (
    <DataTable caption='dev.components.table.caption' columns={invoiceColumns} empty={{ text: 'dev.components.table.emptyInvoices' }}
      source={{ queryKey: ['dev', 'sales-invoices'], endpoint: '/api/v1/dev/sales-invoices' }} />
  );
}
// example:end

const perRowColumns: Column<SalesInvoice>[] = [
  ...invoiceColumns.slice(0, 3),
  { key: 'total', header: 'dev.components.table.columns.total', type: 'money', currency: (row) => row.currency, sortable: true },
];

/** DataTable part 1 (PK-00-P4-15): the example with data, sorting and pages; a currency per row; then the other states. */
function Tables() {
  const { t } = useTranslation();
  const s = (key: string) => t(`dev.components.table.states.${key}`);
  const state = (endpoint: string, empty: { text: string; action?: ReactNode } = { text: 'dev.components.table.empty' }) => (
    <DataTable caption='dev.components.table.caption' columns={invoiceColumns} empty={empty} source={{ queryKey: ['dev', endpoint], endpoint: `/api/v1/dev/${endpoint}` }} />
  );
  const label = (text: string) => <p className='mb-3 text-label-sm text-text-sub-600'>{text}</p>;
  return (
    <Section name='DataTable'>
      <p className='text-paragraph-sm text-text-sub-600'>{t('dev.components.table.note')}</p>
      <Example>
        <DataTableExample />
      </Example>
      <Example>
        {label(s('perRow'))}
        <DataTable caption='dev.components.table.caption' columns={perRowColumns} defaultSort='-total' perPage={25} empty={{ text: 'dev.components.table.empty' }} source={{ queryKey: ['dev', 'sales-invoices', 'per-row'], endpoint: '/api/v1/dev/sales-invoices' }} />
      </Example>
      <Example>
        {label(s('loading'))}
        {state('loading')}
      </Example>
      <Example>
        {label(s('empty'))}
        {state('empty', {
          text: 'dev.components.table.emptyInvoices',
          action: (
            <Button.Root variant='primary' mode='filled' size='small'>
              <Button.Icon as={RiAddLine} />
              {t('dev.components.table.emptyAction')}
            </Button.Root>
          ),
        })}
      </Example>
      <Example>
        {label(s('error'))}
        {state('error')}
      </Example>
      <Example>
        {label(s('bulk'))}
        <DataTable caption='dev.components.table.caption' columns={withMenu} bulkActions={bulkActions} empty={{ text: 'dev.components.table.empty' }} source={{ queryKey: ['dev', 'sales-invoices', 'bulk'], endpoint: '/api/v1/dev/sales-invoices' }} />
      </Example>
      <Example>
        {label(s('totals'))}
        <DataTable caption='dev.components.table.caption' columns={invoiceColumns} totals perPage={25} empty={{ text: 'dev.components.table.empty' }} source={{ queryKey: ['dev', 'sales-invoices', 'totals'], endpoint: '/api/v1/dev/sales-invoices' }} />
      </Example>
    </Section>
  );
}

// DataTable part 2 (PK-00-P4-16): the safe bulk actions and a row menu. The mocked delete refuses the
// last ticked draft, so the bar shows a failed row with the server's message.
const bulkActions: BulkAction<SalesInvoice>[] = [
  { key: 'print', run: async (ids) => void toast.show({ message: i18n.t('dev.components.table.printed', { count: ids.length }), tone: 'information' }) },
  { key: 'export', run: async (ids) => void toast.show({ message: i18n.t('dev.components.table.exported', { count: ids.length }), tone: 'information' }) },
  {
    key: 'deleteDrafts',
    enabled: (rows) => rows.every((row) => row.status === 'draft'),
    run: async (ids) => {
      await wait(800);
      return { failed: ids.length > 1 ? [{ id: ids.at(-1)!, message: i18n.t('dev.components.table.notDraft') }] : [] };
    },
  },
];

const withMenu: Column<SalesInvoice>[] = [
  ...invoiceColumns,
  {
    key: 'actions',
    header: 'table.rowActions',
    type: 'actions',
    actions: (row) => [
      { key: 'open', label: 'dev.components.table.rowOpen', icon: RiEyeLine, onSelect: () => toast.show({ message: row.number ?? row.partner.name, tone: 'information' }) },
      ...(row.status === 'draft' ? [{ key: 'delete', label: 'dev.components.table.rowDelete', icon: RiDeleteBinLine, tone: 'error' as const, onSelect: () => {} }] : []),
    ],
  },
];

const filterFields: FilterField[] = [
  { kind: 'search', label: 'dev.components.filters.searchInvoices' },
  {
    kind: 'select',
    name: 'status',
    label: 'dev.components.filters.status',
    options: (['draft', 'approved', 'partially_paid', 'paid', 'cancelled'] as const).map((state) => ({ value: state, label: `status.invoice.${state}` })),
  },
  {
    kind: 'dateRange',
    name: 'date',
    label: 'dev.components.filters.date',
    quick: { month: { from: '2026-11-01', to: '2026-11-30' }, period: { from: '2026-11-01', to: '2026-11-30' }, year: { from: '2026-01-01', to: '2026-12-31' } },
  },
  { kind: 'picker', name: 'partner_id', label: 'dev.components.filters.customer', endpoint: '/api/v1/dev/partners', display: { code: 'code', name: 'name' } },
  { kind: 'toggle', name: 'overdue', label: 'dev.components.filters.overdue' },
];

type PickerState = 'closed' | 'searching' | 'results' | 'noMatch' | 'error';
const PICKER_STATES: PickerState[] = ['closed', 'searching', 'results', 'noMatch', 'error'];

/**
 * EntityPicker (PK-00-P4-17) in each state, inside FormField as a form places it. Each works when
 * used; `?picker=results` (or `searching`, `noMatch`, `error`) opens that one on load, for the screenshots.
 */
function Pickers() {
  const { t } = useTranslation();
  const p = (key: string) => t(`dev.components.picker.${key}`);
  const [params] = useSearchParams();
  const asked = params.get('picker') as PickerState | null;
  const opened = (state: PickerState, search = '') => (asked === state ? search : undefined);
  const [values, setValues] = useState<Record<PickerState, number | null>>({ closed: 1101, searching: null, results: 1102, noMatch: null, error: null });
  const value = (state: PickerState) => ({ value: values[state], onChange: (entity: { id: number } | null) => setValues((v) => ({ ...v, [state]: entity?.id ?? null })) });
  const account = { display: { code: 'code', name: 'name_ar' }, params: { 'filter[postable]': '1' } } as const;

  return (
    <Section name='EntityPicker'>
      <p className='text-paragraph-sm text-text-sub-600'>{p('note')}</p>
      <div className='grid gap-x-4 gap-y-6 sm:grid-cols-2'>
        {PICKER_STATES.map((state) => (
          <FormField key={state} name={`picker-${state}`} label={p(state === 'noMatch' ? 'partner' : 'account')} hint={p(`states.${state}`)}>
            {(control) =>
              state === 'noMatch' ? (
                <EntityPicker<PickerPartner> {...control} {...value(state)} endpoint='/api/v1/dev/partners' display={{ code: 'code', name: 'name' }}
                  createAction={{ label: p('newPartner'), to: '/dev/components?returnTo=/dev/components' }} initialSearch={opened(state, p('noMatchText'))} />
              ) : (
                <EntityPicker<PickerAccount> {...control} {...value(state)} {...account} initialSearch={opened(state)}
                  endpoint={state === 'searching' ? '/api/v1/dev/loading' : state === 'error' ? '/api/v1/dev/error' : '/api/v1/dev/accounts'} />
              )
            }
          </FormField>
        ))}
      </div>
    </Section>
  );
}

/** A journal line as the S2-06 form holds it: ids for the API, the picked records for the boxes. */
type DevLine = {
  account_id: number | null;
  account: PickerAccount | null;
  partner_id: number | null;
  partner: PickerPartner | null;
  description: string;
  currency: string;
  exchange_rate: string;
  debit: Money;
  credit: Money;
};

const CURRENCIES: Record<string, { code: string; decimal_places: number }> = { ILS: { code: 'ILS', decimal_places: 2 }, USD: { code: 'USD', decimal_places: 2 }, JOD: { code: 'JOD', decimal_places: 3 } };
const lineCurrency = (line: DevLine) => CURRENCIES[line.currency] ?? CURRENCIES.ILS!;
const account = (code: string) => pickerAccounts.find((a) => a.code === code)!;
const devLine = (code: string | null, fields: Partial<DevLine> = {}): DevLine => ({
  account_id: code ? Number(code) : null,
  account: code ? account(code) : null,
  partner_id: null,
  partner: null,
  description: '',
  currency: 'ILS',
  exchange_rate: '1',
  debit: '',
  credit: '',
  ...fields,
});
const emptyDevLine = () => devLine(null);

// A cash sale in two currencies, paid partly by a customer: the base cells are the preview's strings.
const manyLines = (say: (key: string) => string): DevLine[] => [
  devLine('1101', { description: say('cash'), debit: '1500.00' }),
  devLine('1111', { description: say('usd'), currency: 'USD', exchange_rate: '3.7000', debit: '400.00' }),
  devLine('1102', { partner_id: pickerPartners[0]!.id, partner: pickerPartners[0]!, description: say('onAccount'), debit: '620.00' }),
  devLine('4101', { description: say('sales'), credit: '3600.00' }),
];
const manyPreview = [
  { base_debit: '1500.0000', base_credit: null },
  { base_debit: '1480.0000', base_credit: null },
  { base_debit: '620.0000', base_credit: null },
  { base_debit: null, base_credit: '3600.0000' },
];

const LINE_STATES = ['empty', 'many', 'error', 'readOnly'] as const;

/** The error example's third line has no partner yet and its fourth no amount: what the server names. */
function devLines(state: (typeof LINE_STATES)[number], say: (key: string) => string): DevLine[] {
  if (state === 'empty') return [emptyDevLine(), emptyDevLine()];
  const lines = manyLines(say);
  if (state !== 'error') return lines;
  return lines.map((line, i) => (i === 2 ? { ...line, partner_id: null, partner: null } : i === 3 ? { ...line, credit: '' } : line));
}

/** LinesEditor (PK-00-P4-18): a new entry's two empty lines, many lines with the preview's base cells, a line in error, a booked entry. */
function Lines() {
  const { t } = useTranslation();
  const l = (key: string) => t(`dev.components.lines.${key}`);
  return (
    <Section name='LinesEditor'>
      <p className='text-paragraph-sm text-text-sub-600'>{l('note')}</p>
      {LINE_STATES.map((state) => (
        <Example key={state}>
          <div className='flex flex-col gap-3'>
            <h3 className='text-label-sm text-text-strong-950'>{l(`states.${state}`)}</h3>
            <LinesExample state={state} />
          </div>
        </Example>
      ))}
    </Section>
  );
}

function LinesExample({ state }: { state: (typeof LINE_STATES)[number] }) {
  const { t } = useTranslation();
  const form = useForm<{ lines: DevLine[] }>({ defaultValues: { lines: devLines(state, (key) => t(`dev.components.lines.sample.${key}`)) } });
  const preview = state === 'empty' ? [] : manyPreview;
  const columns: LineColumn<DevLine>[] = [
    { key: 'account_id', header: 'dev.components.lines.account', width: 'lg', control: { type: 'picker', endpoint: '/api/v1/dev/accounts', params: { 'filter[postable]': '1' }, display: { code: 'code', name: 'name_ar' }, entity: 'account' } },
    { key: 'partner_id', header: 'dev.components.lines.partner', width: 'md', visible: (line) => line.account?.is_control === true, control: { type: 'picker', endpoint: '/api/v1/dev/partners', display: { code: 'code', name: 'name' }, entity: 'partner' } },
    { key: 'description', header: 'dev.components.lines.description', width: 'fill', control: { type: 'text' } },
    { key: 'currency', header: 'dev.components.lines.currency', width: 'xs', control: { type: 'select', options: Object.keys(CURRENCIES).map((code) => ({ value: code, label: code })) } },
    { key: 'exchange_rate', header: 'dev.components.lines.rate', width: 'xs', visible: (line) => line.currency !== 'ILS', control: { type: 'text', ltr: true } },
    { key: 'debit', header: 'dev.components.lines.debit', width: 'sm', control: { type: 'money', currency: lineCurrency } },
    { key: 'credit', header: 'dev.components.lines.credit', width: 'sm', control: { type: 'money', currency: lineCurrency } },
    { key: 'base_debit', header: 'dev.components.lines.baseDebit', width: 'sm', readOnly: true, control: { type: 'money', currency: () => CURRENCIES.ILS! }, value: (_line, i) => preview[i]?.base_debit },
    { key: 'base_credit', header: 'dev.components.lines.baseCredit', width: 'sm', readOnly: true, control: { type: 'money', currency: () => CURRENCIES.ILS! }, value: (_line, i) => preview[i]?.base_credit },
  ];
  // One object per answer, as a screen keeps its mutation's errors.
  const errors = useMemo(() => (state === 'error' ? { 'lines.2.partner_id': [t('dev.components.lines.partnerRequired')], 'lines.3.credit': [t('dev.components.lines.amountRequired')] } : undefined), [state, t]);
  return (
    <FormProvider {...form}>
      <LinesEditor<DevLine> name='lines' caption='dev.components.lines.caption' columns={columns} newLine={emptyDevLine} errors={errors} readOnly={state === 'readOnly'} />
    </FormProvider>
  );
}

/** FilterBar (PK-00-P4-16) over the DataTable that reads its filters from the address. */
function Filters() {
  const { t } = useTranslation();
  return (
    <Section name='FilterBar'>
      <p className='text-paragraph-sm text-text-sub-600'>{t('dev.components.filters.note')}</p>
      <FilterBar fields={filterFields} />
      <DataTable caption='dev.components.table.caption' columns={invoiceColumns} urlFilters totals empty={{ text: 'dev.components.filters.empty' }} source={{ queryKey: ['dev', 'sales-invoices', 'filtered'], endpoint: '/api/v1/dev/sales-invoices' }} />
    </Section>
  );
}

type DialogKey = 'post' | 'deactivate' | 'block' | 'failed';
const DIALOGS: DialogKey[] = ['post', 'deactivate', 'block', 'failed'];
const TONES: ToastTone[] = ['success', 'information', 'warning'];
const ILS = { code: 'ILS', decimal_places: 2 };
const JOD = { code: 'JOD', decimal_places: 3 };
const wait = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms));

/** FormField, MoneyInput and DateInput (PK-00-P4-14), each in every state. */
function Inputs() {
  const { t } = useTranslation();
  const f = (key: string) => t(`dev.components.inputs.field.${key}`);
  const m = (key: string) => t(`dev.components.inputs.money.${key}`);
  const dt = (key: string) => t(`dev.components.inputs.date.${key}`);
  const [amounts, setAmounts] = useState<Record<string, Money>>({ empty: '', typed: '1250.5', jod: '7.250', negative: '-30.25', error: '10.12' });
  const amount = (key: string) => ({ value: amounts[key] ?? '', onChange: (value: Money) => setAmounts((a) => ({ ...a, [key]: value })) });
  const [dates, setDates] = useState<Record<string, string>>({ empty: '', typed: '2026-03-01', error: '2026-03-15', disabled: '2026-03-31' });
  const date = (key: string) => ({ value: dates[key] ?? '', onChange: (value: string) => setDates((d) => ({ ...d, [key]: value })) });
  const grid = 'grid gap-4 sm:grid-cols-2';
  const text = (control: FieldControl, props: { ltr?: boolean; defaultValue?: string } = {}) => (
    <Input.Root hasError={control['aria-invalid']}>
      <Input.Wrapper>
        <Input.Input {...control} dir={props.ltr ? 'ltr' : undefined} className={props.ltr ? 'text-end' : undefined} defaultValue={props.defaultValue} />
      </Input.Wrapper>
    </Input.Root>
  );

  return (
    <>
      <Section name='FormField'>
        <div className={grid}>
          <FormField name='name' label={f('name')} hint={f('nameHint')} required>
            {(control) => text(control, { defaultValue: f('nameValue') })}
          </FormField>
          <FormField name='email' label={f('email')} hint={f('emailHint')} required errors={{ email: [f('emailTaken')] }}>
            {(control) => text(control, { ltr: true, defaultValue: 'salma.khatib@alrayan.ps' })}
          </FormField>
          <FormField name='code' label={f('code')} hint={f('codeHint')} disabled>
            {(control) => text(control, { ltr: true, defaultValue: '1101' })}
          </FormField>
        </div>
      </Section>

      <Section name='MoneyInput'>
        <div className={grid}>
          <FormField name='empty' label={m('empty')}>
            {(control) => <MoneyInput {...control} {...amount('empty')} currency={ILS} />}
          </FormField>
          <FormField name='typed' label={m('typed')} hint={m('typedHint')} required>
            {(control) => <MoneyInput {...control} {...amount('typed')} currency={ILS} />}
          </FormField>
          <FormField name='jod' label={m('jod')}>
            {(control) => <MoneyInput {...control} {...amount('jod')} currency={JOD} />}
          </FormField>
          <FormField name='negative' label={m('negative')} hint={m('negativeHint')}>
            {(control) => <MoneyInput {...control} {...amount('negative')} currency={ILS} negative />}
          </FormField>
          <FormField name='lines.2.debit' label={m('error')} errors={{ 'lines.2.debit': [m('invalid')] }}>
            {(control) => <MoneyInput {...control} {...amount('error')} currency={ILS} />}
          </FormField>
          <FormField name='total' label={m('readOnly')}>
            {(control) => <MoneyInput {...control} value='12500.7500' onChange={() => {}} currency={ILS} readOnly />}
          </FormField>
        </div>
      </Section>

      <Section name='DateInput'>
        <div className={grid}>
          <FormField name='due' label={dt('empty')}>
            {(control) => <DateInput {...control} {...date('empty')} />}
          </FormField>
          <FormField
            name='entry_date'
            label={dt('typed')}
            required
            hint={
              <>
                {dt('gives')}{' '}
                <bdi dir='ltr' className='num'>
                  {dates.typed || '—'}
                </bdi>
              </>
            }
          >
            {(control) => <DateInput {...control} {...date('typed')} />}
          </FormField>
          <FormField name='invoice_date' label={dt('error')} errors={{ invoice_date: [dt('locked')] }}>
            {(control) => <DateInput {...control} {...date('error')} />}
          </FormField>
          <FormField name='posted_at' label={dt('disabled')} disabled>
            {(control) => <DateInput {...control} {...date('disabled')} />}
          </FormField>
        </div>
      </Section>
    </>
  );
}

const SHAPES: SkeletonShape[] = ['list', 'form', 'document', 'report', 'tree', 'cards'];

/** StateBlock (PK-00-P4-08): loading in each page's shape, empty with its next action, error with retry. */
function States() {
  const { t } = useTranslation();
  const b = (key: string) => t(`dev.components.stateBlock.${key}`);
  const label = (text: string) => <h3 className='mb-3 text-label-sm text-text-strong-950'>{text}</h3>;
  return (
    <Section name='StateBlock'>
      <p className='text-paragraph-sm text-text-sub-600'>{b('note')}</p>
      <div className='grid gap-x-6 gap-y-8 lg:grid-cols-2'>
        {SHAPES.map((shape) => (
          <div key={shape} className='min-w-0'>
            {label(b(`shapes.${shape}`))}
            <StateBlock state='loading' shape={shape} />
          </div>
        ))}
        <div className='min-w-0'>
          {label(b('empty'))}
          <StateBlock
            state='empty'
            text={b('emptyText')}
            action={
              <Button.Root variant='primary' mode='filled' size='small'>
                <Button.Icon as={RiAddLine} />
                {b('emptyAction')}
              </Button.Root>
            }
          />
        </div>
        <div className='min-w-0'>
          {label(b('error'))}
          <StateBlock state='error' message={b('errorText')} onRetry={() => {}} />
        </div>
      </div>
    </Section>
  );
}

const USD = { code: 'USD', decimal_places: 2 };

/** TotalsPanel (PK-00-P4-19): the API's figures as given; the difference row follows the API's `balanced`. */
function Totals() {
  const { t } = useTranslation();
  const k = (key: string) => `dev.components.totals.${key}`;
  const entry = (credit: Money, difference: Money): TotalsRow[] => [
    { label: k('debit'), amount: '2500.0000', currency: ILS, emphasis: 'total' },
    { label: k('credit'), amount: credit, currency: ILS, emphasis: 'total' },
    { label: k('difference'), amount: difference, currency: ILS, emphasis: 'difference' },
  ];
  const examples: [state: string, panel: ReactNode][] = [
    ['balanced', <TotalsPanel caption={k('entry')} rows={entry('2500.0000', '0.0000')} balanced />],
    ['unbalanced', <TotalsPanel caption={k('entry')} rows={entry('2350.0000', '150.0000')} balanced={false} />],
    [
      'invoice',
      <TotalsPanel
        caption={k('invoice')}
        rows={[
          { label: k('subtotal'), amount: '1450.0000', currency: ILS },
          { label: k('discount'), amount: null, currency: ILS },
          { label: k('tax'), amount: '232.0000', currency: ILS },
          { label: k('total'), amount: '1682.0000', currency: ILS, emphasis: 'total' },
        ]}
      />,
    ],
    [
      'currencies',
      <TotalsPanel
        caption={k('both')}
        rows={[
          { label: k('usd'), amount: '400.0000', currency: USD },
          { label: k('ils'), amount: '1480.0000', currency: ILS, emphasis: 'total' },
        ]}
      />,
    ],
  ];
  return (
    <Section name='TotalsPanel'>
      <p className='text-paragraph-sm text-text-sub-600'>{t(k('note'))}</p>
      <div className='grid gap-6 sm:grid-cols-2 lg:grid-cols-4'>
        {examples.map(([state, panel]) => (
          <div key={state} className='flex min-w-0 flex-col gap-3'>
            <h3 className='text-label-sm text-text-strong-950'>{t(k(`states.${state}`))}</h3>
            {panel}
          </div>
        ))}
      </div>
    </Section>
  );
}

type PrintExample = 'one' | 'three';
const PRINT_EXAMPLES: PrintExample[] = ['one', 'three'];

/** A printed table: the header on every page, amounts flush right in `dir="ltr"`. */
function PrintTable({ caption, columns, rows }: { caption: string; columns: { header: string; money?: boolean }[]; rows: ReactNode[][] }) {
  return (
    <Table.Root aria-label={caption}>
      <Table.Header>
        <Table.Row>
          {columns.map((column) => (
            <Table.Head key={column.header} scope='col' className='whitespace-nowrap'>
              {column.header}
            </Table.Head>
          ))}
        </Table.Row>
      </Table.Header>
      <Table.Body spacing={0}>
        {rows.map((cells, i) => (
          <Table.Row key={i} className='border-b border-stroke-soft-200 last:border-b-0'>
            {cells.map((cell, j) => (
              <Table.Cell key={j} className={cn('h-auto px-3 py-1.5 text-paragraph-sm whitespace-nowrap', !columns[j]!.money && 'text-text-strong-950')}>
                {columns[j]!.money ? (
                  <span dir='ltr' className='num text-text-strong-950'>
                    {cell}
                  </span>
                ) : (
                  cell
                )}
              </Table.Cell>
            ))}
          </Table.Row>
        ))}
      </Table.Body>
    </Table.Root>
  );
}

/** Label and value pairs of a printed document's head. */
function PrintInfo({ items }: { items: [label: string, value: ReactNode][] }) {
  return (
    <dl className='grid grid-cols-2 gap-x-6 gap-y-2 sm:grid-cols-3'>
      {items.map(([label, value]) => (
        <div key={label} className='flex min-w-0 flex-col gap-0.5'>
          <dt className='text-paragraph-xs text-text-sub-600'>{label}</dt>
          <dd className='text-paragraph-sm text-text-strong-950'>{value}</dd>
        </div>
      ))}
    </dl>
  );
}

function Signatures({ names }: { names: string[] }) {
  return (
    <div className='grid grid-cols-3 gap-6'>
      {names.map((name) => (
        <p key={name} className='border-t border-stroke-sub-300 pt-2 mt-10 text-center text-paragraph-sm text-text-sub-600'>
          {name}
        </p>
      ))}
    </div>
  );
}

const amount = (value: Money) => formatMoney(value, 2);
const code = (value: string) => (
  <bdi dir='ltr' className='num'>
    {value}
  </bdi>
);

// Forty-eight lines of a sales invoice, six items over again, with the API's line figures and totals.
const INVOICE_ITEMS: [quantity: string, price: Money, net: Money, tax: Money, total: Money][] = [
  ['4', '95.0000', '380.0000', '60.8000', '440.8000'],
  ['2', '210.0000', '420.0000', '67.2000', '487.2000'],
  ['20', '6.5000', '130.0000', '20.8000', '150.8000'],
  ['3', '32.0000', '96.0000', '15.3600', '111.3600'],
  ['10', '18.0000', '180.0000', '28.8000', '208.8000'],
  ['5', '12.0000', '60.0000', '9.6000', '69.6000'],
];
const INVOICE_LINES = Array.from({ length: 48 }, (_, i) => i % INVOICE_ITEMS.length);

function PrintSheet({ example }: { example: PrintExample }) {
  const { t } = useTranslation();
  const e = (key: string) => t(`dev.components.print.entry.${key}`);
  const v = (key: string) => t(`dev.components.print.invoice.${key}`);
  const tk = (key: string) => `dev.components.totals.${key}`;

  if (example === 'one') {
    const j = journalEntry;
    return (
      <PrintLayout
        title={e('title')}
        number={j.number}
        status={<StatusBadge kind='entry' state='posted' />}
        footer={<Signatures names={[`${e('prepared')}: ${j.created.by}`, `${e('posted')}: ${j.posted.by}`, e('approved')]} />}
      >
        <PrintInfo
          items={[
            [e('date'), <span className='num'>{formatDate(j.entry_date)}</span>],
            [e('period'), j.period],
            [e('branch'), j.branch],
            [e('reference'), code(j.reference)],
            [e('description'), j.description],
          ]}
        />
        <PrintTable
          caption={e('title')}
          columns={[{ header: '#' }, { header: e('account') }, { header: e('lineDescription') }, { header: e('debit'), money: true }, { header: e('credit'), money: true }]}
          rows={j.lines.map((line) => [
            code(String(line.id)),
            <>
              {code(line.account.code)} {line.account.name}
            </>,
            line.description,
            line.base_debit ? amount(line.base_debit) : '—',
            line.base_credit ? amount(line.base_credit) : '—',
          ])}
        />
        <div className='flex justify-end'>
          <div className='w-full max-w-xs'>
            <TotalsPanel
              caption={tk('entry')}
              balanced
              rows={[
                { label: tk('debit'), amount: j.total_debit, currency: ILS, emphasis: 'total' },
                { label: tk('credit'), amount: j.total_credit, currency: ILS, emphasis: 'total' },
                { label: tk('difference'), amount: '0.0000', currency: ILS, emphasis: 'difference' },
              ]}
            />
          </div>
        </div>
      </PrintLayout>
    );
  }

  const items = t('dev.components.print.invoice.items', { returnObjects: true }) as string[];
  return (
    <PrintLayout
      title={v('title')}
      number='SI-2026-00001'
      status={<StatusBadge kind='invoice' state='approved' />}
      footer={
        <div className='flex flex-col gap-2'>
          <p className='text-paragraph-sm text-text-sub-600'>{settingsAnswer.data.settings.invoice_footer}</p>
          <Signatures names={[v('receiver'), v('accountant')]} />
        </div>
      }
    >
      <PrintInfo
        items={[
          [v('customer'), <bdi>{v('customerName')}</bdi>],
          [t('print.taxNumber'), code('401556789')],
          [v('date'), <span className='num'>{formatDate('2026-11-18')}</span>],
          [v('due'), <span className='num'>{formatDate('2026-12-18')}</span>],
          [v('address'), v('customerAddress')],
        ]}
      />
      <PrintTable
        caption={v('title')}
        columns={[{ header: '#' }, { header: v('item') }, { header: v('quantity'), money: true }, { header: v('price'), money: true }, { header: v('net'), money: true }, { header: v('tax'), money: true }, { header: v('lineTotal'), money: true }]}
        rows={INVOICE_LINES.map((item, i) => {
          const [quantity, price, net, tax, total] = INVOICE_ITEMS[item]!;
          return [code(String(i + 1)), items[item], quantity, amount(price), amount(net), amount(tax), amount(total)];
        })}
      />
      {/* The totals and `total_in_words` from the API (decision 41) under them, kept together at the end side. */}
      <div data-print='totals' className='ms-auto w-full max-w-xs space-y-2'>
        <TotalsPanel
          caption={tk('invoice')}
          rows={[
            { label: tk('subtotal'), amount: '10128.0000', currency: ILS },
            { label: tk('discount'), amount: '0.0000', currency: ILS },
            { label: tk('tax'), amount: '1620.4800', currency: ILS },
            { label: tk('total'), amount: '11748.4800', currency: ILS, emphasis: 'total' },
          ]}
        />
        <p className='text-paragraph-sm text-text-strong-950'>{v('inWords')}</p>
      </div>
      <PrintInfo items={[[v('notes'), v('notesValue')]]} />
    </PrintLayout>
  );
}

/** PrintLayout (PK-00-P4-19): a one-page journal entry and a three-page tax invoice, each with its print preview. */
function Prints() {
  const { t } = useTranslation();
  const r = (key: string) => t(`dev.components.print.${key}`);
  return (
    <Section name='PrintLayout'>
      <p className='text-paragraph-sm text-text-sub-600'>{r('note')}</p>
      {PRINT_EXAMPLES.map((example) => (
        <Example key={example}>
          <div className='flex flex-col gap-4'>
            <div className='flex flex-wrap items-center justify-between gap-2'>
              <h3 className='text-label-sm text-text-strong-950'>{r(example)}</h3>
              <Button.Root asChild variant='neutral' mode='stroke' size='small'>
                <Link to={`/dev/components?print=${example}`}>
                  <Button.Icon as={RiPrinterLine} />
                  {r('open')}
                </Link>
              </Button.Root>
            </div>
            <div className='rounded-xl bg-bg-weak-50 p-3 sm:p-6'>
              <PrintSheet example={example} />
            </div>
          </div>
        </Example>
      ))}
    </Section>
  );
}

export function SharedComponents() {
  const { t } = useTranslation();
  const queryClient = useQueryClient();
  // The mocked API answers only on dev pages; leaving forgets the "/me" it gave.
  useEffect(() => () => queryClient.removeQueries({ queryKey: meQueryKey }), [queryClient]);
  const [params] = useSearchParams();
  const asked = params.get('dialog') as DialogKey | null;
  // `?dialog=post` opens that dialog on load, for the screenshots.
  const [dialog, setDialog] = useState<DialogKey | null>(asked && DIALOGS.includes(asked) ? asked : null);
  const d = (key: string) => t(`dev.components.dialog.${key}`);
  const h = (key: string) => t(`dev.components.header.${key}`);
  const body = (key: DialogKey) => <Trans i18nKey={`dev.components.dialog.${key}.body`} components={{ num: <bdi dir='ltr' className='num' /> }} />;
  const print = params.get('print') as PrintExample | null;

  const confirm = async (key: DialogKey) => {
    await wait(2000);
    if (key === 'failed') throw new Error('period_locked');
  };

  if (print && PRINT_EXAMPLES.includes(print)) {
    return (
      <main className='min-h-screen bg-bg-weak-50 px-4 py-8 md:px-8'>
        <PrintSheet example={print} />
      </main>
    );
  }

  return (
    <main className='min-h-screen bg-bg-weak-50 px-4 py-8 text-text-strong-950 md:px-8'>
      <div className='mx-auto flex max-w-[1200px] flex-col gap-4'>
        <div className='mb-4'>
          <PageHeader title={t('dev.components.title')} line={t('dev.components.intro')} />
        </div>

        <Section name='PageHeader'>
          <Example>
            <PageHeader
              autoFocus={false}
              title={h('list.title')}
              line={h('list.line')}
              actions={[
                { label: h('list.columns'), onClick: () => {} },
                { label: h('list.export'), icon: RiDownloadLine, onClick: () => {} },
              ]}
              mainAction={{ label: h('list.main'), icon: RiAddLine, onClick: () => {} }}
            />
          </Example>
          <Example>
            <PageHeader
              autoFocus={false}
              title={h('draft.title')}
              status={<StatusBadge kind='entry' state='draft' />}
              unsaved
              menu={[{ label: h('draft.delete'), icon: RiDeleteBinLine, tone: 'error', onClick: () => {} }]}
              actions={[{ label: h('draft.save'), onClick: () => {} }]}
              mainAction={{ label: h('draft.main'), onClick: () => {} }}
            />
          </Example>
          <Example>
            <PageHeader
              autoFocus={false}
              title={h('posted.title')}
              line={h('posted.line')}
              status={<StatusBadge kind='entry' state='posted' />}
              menu={[
                { label: h('posted.reverse'), icon: RiArrowGoBackLine, onClick: () => {} },
                { label: h('posted.history'), icon: RiHistoryLine, onClick: () => {} },
              ]}
              actions={[
                { label: h('posted.pdf'), onClick: () => {} },
                { label: h('posted.print'), icon: RiPrinterLine, onClick: () => {} },
              ]}
            />
          </Example>
          <Example>
            <PageHeader autoFocus={false} title={h('readOnly.title')} line={h('readOnly.line')} status={<StatusBadge kind='subscription' state='expired' />} />
          </Example>
          <Example>
            <PageHeader autoFocus={false} title={h('plain.title')} />
          </Example>
        </Section>

        <Section name='StatusBadge'>
          <dl className='grid gap-x-6 gap-y-4 sm:grid-cols-[max-content_1fr]'>
            {(Object.entries(STATUS_STATES) as [StatusKind, readonly string[]][]).map(([kind, states]) => (
              <div key={kind} className='contents'>
                <dt className='text-label-sm text-text-sub-600 sm:pt-0.5'>{t(`dev.components.kinds.${kind}`)}</dt>
                <dd className='-mt-2 flex flex-wrap gap-2 sm:mt-0'>
                  {states.map((state) => (
                    <StatusBadge key={state} kind={kind} state={state as never} />
                  ))}
                </dd>
              </div>
            ))}
            <dt className='text-label-sm text-text-sub-600 sm:pt-0.5'>{t('dev.components.kinds.overdue')}</dt>
            <dd className='-mt-2 flex flex-wrap gap-2 sm:mt-0'>
              <StatusBadge kind='invoice' state='approved' overdue />
              <StatusBadge kind='invoice' state='partially_paid' overdue />
            </dd>
          </dl>
        </Section>

        <States />

        <Inputs />

        <Pickers />

        <Lines />

        <Tables />

        <Filters />

        <Totals />

        <Prints />

        <Section name='ConfirmDialog'>
          <p className='text-paragraph-sm text-text-sub-600'>{d('note')}</p>
          <div className='flex flex-wrap gap-2'>
            {DIALOGS.map((key) => (
              <Button.Root key={key} variant='neutral' mode='stroke' size='small' onClick={() => setDialog(key)}>
                {d(`${key}.open`)}
              </Button.Root>
            ))}
          </div>
          {DIALOGS.map((key) => (
            <ConfirmDialog
              key={key}
              open={dialog === key}
              onOpenChange={(open) => setDialog(open ? key : null)}
              title={d(`${key}.title`)}
              body={body(key)}
              confirmLabel={d(`${key}.confirm`)}
              tone={key === 'deactivate' || key === 'block' ? 'error' : 'neutral'}
              typeToConfirm={key === 'block' ? d('block.company') : undefined}
              error={key === 'failed' ? d('failed.error') : undefined}
              onConfirm={() => confirm(key)}
            />
          ))}
        </Section>

        <Section name='Toast'>
          <div className='flex flex-wrap gap-2'>
            {TONES.map((tone) => (
              <Button.Root key={tone} variant='neutral' mode='stroke' size='small' onClick={() => toast.show({ message: t(`dev.components.toast.${tone}`), tone })}>
                {t(`dev.components.toast.show.${tone}`)}
              </Button.Root>
            ))}
          </div>
        </Section>
      </div>
    </main>
  );
}

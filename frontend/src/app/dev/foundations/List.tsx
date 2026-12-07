import { RiAddLine, RiArrowLeftSLine, RiArrowRightSLine, RiCloseLine, RiDeleteBinLine, RiDownloadLine, RiEqualizer2Line, RiFilter3Line, RiLayoutColumnLine, RiMore2Fill, RiPrinterLine, RiSearchLine, RiUserAddLine } from '@remixicon/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { ListPage } from '@/components/shared/layout/list-page';
import { StatsStrip, StatsStripSkeleton, type StatFigure } from '@/components/shared/layout/stats-strip';
import { StateBlock } from '@/components/shared/state-block';
import * as Alert from '@/components/ui/alert';
import * as Button from '@/components/ui/button';
import * as CompactButton from '@/components/ui/compact-button';
import * as Hint from '@/components/ui/hint';
import * as Input from '@/components/ui/input';
import * as Label from '@/components/ui/label';
import * as Modal from '@/components/ui/modal';
import * as Pagination from '@/components/ui/pagination';
import * as Select from '@/components/ui/select';
import * as Switch from '@/components/ui/switch';
import { formatMoney } from '@/lib/money';
import { invoiceMeta, invoices, type InvoiceRow } from '@/test/mocks/foundations';
import { DevFrame, DevHeader, useDevState } from './frame';
import { PlaceholderTable, StatusWord, type PlaceholderColumn } from './parts';

// `/dev/foundations/list` (PK-00-P4-09): ListPage filled with a sales-invoices placeholder, in each
// of its states, and the one dialog form of ui-prompts 1.3.

const STATES = ['data', 'loading', 'empty', 'error', 'readOnly', 'selected'] as const;

function CustomerDialog() {
  const { t } = useTranslation();
  return (
    <Modal.Root>
      <Modal.Trigger asChild>
        <Button.Root variant='neutral' mode='stroke' size='xsmall'>
          <Button.Icon as={RiUserAddLine} />
          {t('dev.foundations.list.dialog.open')}
        </Button.Root>
      </Modal.Trigger>
      <Modal.Content fullOnPhone>
        <Modal.Header title={t('dev.foundations.list.dialog.title')} />
        <form id='dev-customer-form' className='flex flex-col gap-4 p-5' onSubmit={(event) => event.preventDefault()}>
          <div className='flex flex-col gap-1'>
            <Label.Root htmlFor='dev-customer-name'>{t('dev.foundations.list.dialog.name')}</Label.Root>
            <Input.Root>
              <Input.Wrapper>
                <Input.Input id='dev-customer-name' />
              </Input.Wrapper>
            </Input.Root>
            <Hint.Root>{t('dev.foundations.list.dialog.hint')}</Hint.Root>
          </div>
          <div className='flex flex-col gap-1'>
            <Label.Root htmlFor='dev-customer-phone'>{t('dev.foundations.list.dialog.phone')}</Label.Root>
            <Input.Root>
              <Input.Wrapper>
                <Input.Input id='dev-customer-phone' type='tel' dir='ltr' />
              </Input.Wrapper>
            </Input.Root>
          </div>
        </form>
        {/* The main action first, at the start side, then "إلغاء". */}
        <Modal.Footer>
          <Button.Root type='submit' form='dev-customer-form' variant='primary' mode='filled' size='small' className='w-full'>
            {t('dev.foundations.list.dialog.save')}
          </Button.Root>
          <Modal.Close asChild>
            <Button.Root variant='neutral' mode='stroke' size='small' className='w-full'>
              {t('dev.foundations.list.dialog.cancel')}
            </Button.Root>
          </Modal.Close>
        </Modal.Footer>
      </Modal.Content>
    </Modal.Root>
  );
}

export function ListFoundation() {
  const [state, picker] = useDevState(STATES);
  return (
    <DevFrame>
      {picker}
      {/* Each state starts afresh: "صفوف محددة" with two drafts ticked, the others with none. */}
      <ListBody key={state} state={state} />
    </DevFrame>
  );
}

function ListBody({ state }: { state: (typeof STATES)[number] }) {
  const { t } = useTranslation();
  const [showStats, setShowStats] = useState(true);
  const [selected, setTicked] = useState<Set<number>>(() => new Set(state === 'selected' ? [131, 125] : []));
  const readOnly = state === 'readOnly';
  const loaded = state !== 'loading' && state !== 'error';
  const l = (key: string, options?: Record<string, unknown>) => t(`dev.foundations.list.${key}`, options ?? {});

  const columns: PlaceholderColumn<InvoiceRow>[] = [
    { key: 'number', header: t('dev.foundations.columns.number'), type: 'code', value: (row) => row.number },
    { key: 'date', header: t('dev.foundations.columns.date'), type: 'date', value: (row) => row.invoice_date },
    { key: 'partner', header: t('dev.foundations.columns.partner'), type: 'text', value: (row) => row.partner, width: '28%' },
    { key: 'due', header: t('dev.foundations.columns.due'), type: 'date', value: (row) => row.due_date },
    { key: 'total', header: t('dev.foundations.columns.total'), type: 'money', value: (row) => row.total },
    { key: 'remaining', header: t('dev.foundations.columns.remaining'), type: 'money', value: (row) => row.remaining },
    { key: 'status', header: t('dev.foundations.columns.status'), type: 'status', value: (row) => <StatusWord status={row.status} label={t(`dev.foundations.status.${row.status}`)} /> },
  ];

  const s = invoiceMeta.stats;
  const figures: StatFigure[] = [
    { key: 'count', label: l('count'), value: s.count.value, comparison: { change: s.count.change, tone: 'good' } },
    { key: 'invoiced', label: l('invoiced'), value: formatMoney(s.invoiced.value, 2), unit: l('unit'), comparison: { change: s.invoiced.change, tone: 'good' } },
    { key: 'collected', label: l('collected'), value: formatMoney(s.collected.value, 2), unit: l('unit'), comparison: { change: s.collected.change, tone: 'bad' } },
    { key: 'overdue', label: l('overdue'), value: formatMoney(s.overdue.value, 2), unit: l('unit'), note: l('asOfToday') },
  ];

  const table =
    state === 'loading' ? (
      <StateBlock state='loading' shape='list' />
    ) : state === 'error' ? (
      <StateBlock state='error' message={l('error')} onRetry={() => {}} />
    ) : state === 'empty' ? (
      <StateBlock
        state='empty'
        text={l('empty')}
        action={
          <Button.Root variant='primary' mode='filled' size='small'>
            <Button.Icon as={RiAddLine} />
            {l('emptyAction')}
          </Button.Root>
        }
      />
    ) : (
      <PlaceholderTable
        caption={l('title')}
        columns={columns}
        rows={invoices}
        selection={
          readOnly
            ? undefined
            : {
                selected,
                onChange: setTicked,
                allLabel: l('selectAll'),
                rowLabel: (row) => l('selectRow', { number: row.number ?? row.partner }),
              }
        }
        totals={{ label: l('pageTotals'), values: invoiceMeta.page_totals }}
        rowEndHeader={t('dev.foundations.columns.actions')}
        rowEnd={(row) => (
          <CompactButton.Root variant='ghost' size='large' aria-label={l('rowActions', { number: row.number ?? row.partner })}>
            <CompactButton.Icon as={RiMore2Fill} />
          </CompactButton.Root>
        )}
      />
    );

  const onlyDrafts = [...selected].every((id) => invoices.find((row) => row.id === id)?.status === 'draft');
  const bulk =
    selected.size > 0 ? (
      <>
        <span className='px-2.5 text-label-sm whitespace-nowrap' aria-live='polite'>
          <span className='num'>{selected.size}</span> {l('selected')}
        </span>
        <Button.Root variant='neutral' mode='ghost' size='xsmall'>
          <Button.Icon as={RiPrinterLine} />
          {l('print')}
        </Button.Root>
        <Button.Root variant='neutral' mode='ghost' size='xsmall'>
          <Button.Icon as={RiDownloadLine} />
          {l('export')}
        </Button.Root>
        <Button.Root variant='error' mode='ghost' size='xsmall' disabled={!onlyDrafts} title={onlyDrafts ? undefined : l('draftsOnly')}>
          <Button.Icon as={RiDeleteBinLine} />
          {l('deleteDrafts')}
        </Button.Root>
        <CompactButton.Root variant='ghost' size='large' aria-label={l('clear')} onClick={() => setTicked(new Set())}>
          <CompactButton.Icon as={RiCloseLine} />
        </CompactButton.Root>
      </>
    ) : undefined;

  return (
    <ListPage
      header={
        <div className='flex flex-col gap-3'>
          <DevHeader title={l('title')} line={l('line')} />
          {readOnly && (
            <Alert.Root variant='lighter' status='information' size='small'>
              {l('readOnly')}
            </Alert.Root>
          )}
        </div>
      }
      toolbar={
        <>
          <Input.Root size='xsmall' className='w-full sm:w-64'>
            <Input.Wrapper>
              <Input.Icon as={RiSearchLine} />
              <Input.Input type='search' data-page-search placeholder={l('search')} aria-label={l('searchLabel')} />
            </Input.Wrapper>
          </Input.Root>
          <Button.Root variant='neutral' mode='stroke' size='xsmall'>
            <Button.Icon as={RiFilter3Line} />
            {l('filter')}
          </Button.Root>
          <Button.Root variant='neutral' mode='stroke' size='xsmall'>
            <Button.Icon as={RiEqualizer2Line} />
            {l('sort')}
          </Button.Root>
          <Label.Root className='flex items-center gap-2'>
            <Switch.Root checked={showStats} onCheckedChange={setShowStats} />
            {l('showStats')}
          </Label.Root>
        </>
      }
      actions={
        <>
          <Button.Root variant='neutral' mode='stroke' size='xsmall'>
            <Button.Icon as={RiLayoutColumnLine} />
            {l('columns')}
          </Button.Root>
          <Button.Root variant='neutral' mode='stroke' size='xsmall'>
            <Button.Icon as={RiDownloadLine} />
            {l('export')}
          </Button.Root>
          {!readOnly && <CustomerDialog />}
          {!readOnly && (
            <Button.Root variant='primary' mode='filled' size='xsmall'>
              <Button.Icon as={RiAddLine} />
              {l('new')}
            </Button.Root>
          )}
        </>
      }
      strip={showStats && state !== 'empty' && (loaded ? <StatsStrip label={l('stats')} figures={figures} /> : state === 'loading' && <StatsStripSkeleton />)}
      table={table}
      bulk={bulk}
      pager={
        loaded &&
        state !== 'empty' && (
          <>
            <div className='flex items-center gap-2 text-paragraph-sm text-text-sub-600'>
              <span id='dev-per-page'>{l('perPage')}</span>
              <Select.Root defaultValue={String(invoiceMeta.per_page)} size='xsmall' variant='compact'>
                <Select.Trigger aria-labelledby='dev-per-page'>
                  <Select.Value />
                </Select.Trigger>
                <Select.Content>
                  {['10', '25', '50', '100'].map((n) => (
                    <Select.Item key={n} value={n}>
                      <span className='num'>{n}</span>
                    </Select.Item>
                  ))}
                </Select.Content>
              </Select.Root>
              <span className='num max-sm:hidden'>{l('range', { from: invoiceMeta.from, to: invoiceMeta.to, total: invoiceMeta.total })}</span>
            </div>
            <Pagination.Root variant='basic'>
              <Pagination.NavButton aria-label={l('previous')} disabled>
                <Pagination.NavIcon as={RiArrowRightSLine} />
              </Pagination.NavButton>
              <Pagination.Item current aria-current='page'>
                <span className='num'>1</span>
              </Pagination.Item>
              <Pagination.Item>
                <span className='num'>2</span>
              </Pagination.Item>
              <Pagination.Item className='max-sm:hidden'>
                <span className='num'>3</span>
              </Pagination.Item>
              <Pagination.Item>
                <span className='num'>{invoiceMeta.last_page}</span>
              </Pagination.Item>
              <Pagination.NavButton aria-label={l('next')}>
                <Pagination.NavIcon as={RiArrowLeftSLine} />
              </Pagination.NavButton>
            </Pagination.Root>
          </>
        )
      }
    />
  );
}

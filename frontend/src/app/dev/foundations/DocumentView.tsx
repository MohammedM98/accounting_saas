import { RiArrowGoBackLine, RiFilePdf2Line, RiHistoryLine, RiInformationLine } from '@remixicon/react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { DocumentViewPage, InfoGrid } from '@/components/shared/layout/document-view-page';
import { StateBlock } from '@/components/shared/state-block';
import * as Alert from '@/components/ui/alert';
import * as Button from '@/components/ui/button';
import * as LinkButton from '@/components/ui/link-button';
import { formatDate, formatMoment } from '@/lib/date';
import { journalEntry, type EntryLine } from '@/test/mocks/foundations';
import { DevFrame, DevHeader, useDevState } from './frame';
import { PlaceholderTable, PlaceholderTotals, StatusWord, type PlaceholderColumn } from './parts';

// `/dev/foundations/document-view` (PK-00-P4-10): DocumentViewPage filled with the journal entry
// view (S2-07, the pattern of every document view): a posted entry, and the same entry once
// reversed with its banner. "للقراءة فقط" is a viewer: print only, no reversal and no history.

const STATES = ['data', 'reversed', 'loading', 'error', 'readOnly'] as const;

export function DocumentViewFoundation() {
  const [state, picker] = useDevState(STATES);
  const { t } = useTranslation();
  const v = (key: string, options?: Record<string, unknown>) => t(`dev.foundations.documentView.${key}`, options ?? {});
  const c = (key: string) => t(`dev.foundations.entry.${key}`);
  const e = journalEntry;

  if (state === 'loading' || state === 'error') {
    return (
      <DevFrame>
        {picker}
        <div className='flex flex-col gap-4'>
          <DevHeader title={c('title')} />
          {state === 'loading' ? <StateBlock state='loading' shape='document' /> : <StateBlock state='error' message={v('loadError')} onRetry={() => {}} />}
        </div>
      </DevFrame>
    );
  }

  const reversed = state === 'reversed';
  const viewer = state === 'readOnly';
  const columns: PlaceholderColumn<EntryLine>[] = [
    { key: 'no', header: '#', type: 'code', value: (row) => String(row.id) },
    {
      key: 'account',
      header: c('account'),
      type: 'text',
      width: '22%',
      // Each account opens its ledger for the entry's dates (S2-09).
      value: (row) => (
        <LinkButton.Root variant='primary' size='medium' underline>
          <span className='num'>{row.account.code}</span> {row.account.name}
        </LinkButton.Root>
      ),
    },
    { key: 'partner', header: c('partner'), type: 'text', value: (row) => row.partner },
    { key: 'costCenter', header: c('costCenter'), type: 'text', value: (row) => row.cost_center },
    { key: 'description', header: c('description'), type: 'text', value: (row) => row.description },
    { key: 'currency', header: c('currency'), type: 'code', value: (row) => row.currency },
    { key: 'debit', header: c('debit'), type: 'money', value: (row) => row.debit },
    { key: 'credit', header: c('credit'), type: 'money', value: (row) => row.credit },
    { key: 'baseDebit', header: c('baseDebit'), type: 'money', value: (row) => row.base_debit },
    { key: 'baseCredit', header: c('baseCredit'), type: 'money', value: (row) => row.base_credit },
  ];
  const by = (who: { by: string; at: string }) => (
    <>
      <bdi>{who.by}</bdi> ·{' '}
      <span dir='ltr' className='num'>
        {formatMoment(who.at)}
      </span>
    </>
  );

  return (
    <DevFrame>
      {picker}
      <DocumentViewPage
        header={
          <>
            <DevHeader title={`${c('title')} ${e.number}`} />
            <StatusWord status={reversed ? 'reversed' : 'posted'} label={reversed ? c('reversed') : c('posted')} />
          </>
        }
        actions={
          <>
            <Button.Root type='button' variant='neutral' mode='stroke' size='small'>
              <Button.Icon as={RiFilePdf2Line} />
              {v('pdf')}
            </Button.Root>
            {!viewer && !reversed && (
              <Button.Root type='button' variant='neutral' mode='stroke' size='small'>
                <Button.Icon as={RiArrowGoBackLine} className='mirror-rtl' />
                {v('reverse')}
              </Button.Root>
            )}
          </>
        }
        onPrint={() => window.print()}
        history={
          !viewer && (
            <Button.Root asChild variant='neutral' mode='ghost' size='small'>
              <Link to='/audit-log?filter[subject_type]=journal_entry&filter[subject_id]=42'>
                <Button.Icon as={RiHistoryLine} />
                {v('history')}
              </Link>
            </Button.Root>
          )
        }
        banners={
          reversed && (
            <Alert.Root variant='lighter' status='warning' size='small'>
              <Alert.Icon as={RiInformationLine} />
              <span>
                {v('reversedBy')}{' '}
                <LinkButton.Root variant='black' size='medium' underline>
                  <span className='num'>{e.reversed_by}</span>
                </LinkButton.Root>
              </span>
            </Alert.Root>
          )
        }
        info={
          <InfoGrid
            items={[
              { key: 'date', label: c('date'), value: <span className='num'>{formatDate(e.entry_date)}</span> },
              { key: 'period', label: c('period'), value: e.period },
              { key: 'year', label: c('year'), value: <span className='num'>{e.fiscal_year}</span> },
              { key: 'type', label: c('type'), value: e.type },
              { key: 'branch', label: c('branch'), value: e.branch },
              { key: 'reference', label: c('reference'), value: <span dir='ltr' className='num'>{e.reference}</span> },
              { key: 'description', label: c('entryDescription'), value: e.description, wide: true },
              { key: 'created', label: c('created'), value: by(e.created) },
              { key: 'posted', label: c('postedBy'), value: by(e.posted) },
            ]}
          />
        }
        lines={<PlaceholderTable caption={c('lines')} columns={columns} rows={e.lines} />}
        totals={
          <PlaceholderTotals
            label={c('totals')}
            rows={[
              [c('totalDebit'), e.total_debit],
              [c('totalCredit'), e.total_credit],
            ]}
            unbalanced={c('unbalanced')}
          />
        }
      />
    </DevFrame>
  );
}

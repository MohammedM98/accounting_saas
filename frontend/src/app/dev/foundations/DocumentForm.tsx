import { RiAddLine, RiErrorWarningLine, RiMore2Fill } from '@remixicon/react';
import { useTranslation } from 'react-i18next';
import { DocumentFormPage } from '@/components/shared/layout/document-form-page';
import { StateBlock } from '@/components/shared/state-block';
import * as Alert from '@/components/ui/alert';
import * as Button from '@/components/ui/button';
import * as CompactButton from '@/components/ui/compact-button';
import { formatDate } from '@/lib/date';
import { filterLists, journalEntry, unbalancedPreview, type EntryLine } from '@/test/mocks/foundations';
import { DevFrame, DevHeader, useDevState } from './frame';
import { ChoiceField, PlaceholderTable, PlaceholderTotals, StatusWord, TextField, type PlaceholderColumn } from './parts';

// `/dev/foundations/document-form` (PK-00-P4-10): DocumentFormPage filled with the journal entry
// form (S2-06, the pattern of every document form). The lines are drawn read-only until
// `LinesEditor` exists; the totals are the preview's strings. "فارغة" is a new entry with two empty
// lines; "تغييرات غير محفوظة" an edited draft whose preview is not balanced yet; "فشل الحفظ" a
// locked period (`423`) at the top and beside the date.

const STATES = ['data', 'empty', 'loading', 'error', 'unsaved', 'saving', 'failed', 'readOnly'] as const;

const emptyLine = (id: number): EntryLine => ({
  id,
  account: { code: '', name: '' },
  partner: null,
  cost_center: null,
  description: null,
  currency: 'ILS',
  rate: null,
  debit: null,
  credit: null,
  base_debit: null,
  base_credit: null,
});

export function DocumentFormFoundation() {
  const [state, picker] = useDevState(STATES);
  return (
    <DevFrame>
      {picker}
      <DocumentFormBody key={state} state={state} />
    </DevFrame>
  );
}

function DocumentFormBody({ state }: { state: (typeof STATES)[number] }) {
  const { t } = useTranslation();
  const d = (key: string, options?: Record<string, unknown>) => t(`dev.foundations.documentForm.${key}`, options ?? {});
  const c = (key: string) => t(`dev.foundations.entry.${key}`);
  const fresh = state === 'empty';
  const readOnly = state === 'readOnly';
  const saving = state === 'saving';
  const failed = state === 'failed';

  if (state === 'loading' || state === 'error') {
    return (
      <div className='flex flex-col gap-4'>
        <DevHeader title={c('title')} />
        {state === 'loading' ? <StateBlock state='loading' shape='document' /> : <StateBlock state='error' message={d('loadError')} onRetry={() => {}} />}
      </div>
    );
  }

  const lines = fresh ? [emptyLine(1), emptyLine(2)] : journalEntry.lines;
  const totals = state === 'unsaved' ? unbalancedPreview : { total_debit: journalEntry.total_debit, total_credit: journalEntry.total_credit, difference: '0.0000', balanced: true };
  const empty = (value: string) => (value === '' ? null : value);

  const columns: PlaceholderColumn<EntryLine>[] = [
    { key: 'no', header: '#', type: 'code', value: (row) => String(row.id) },
    { key: 'account', header: c('account'), type: 'text', width: '18%', value: (row) => empty(`${row.account.code} ${row.account.name}`.trim()) },
    { key: 'partner', header: c('partner'), type: 'text', value: (row) => row.partner },
    { key: 'costCenter', header: c('costCenter'), type: 'text', value: (row) => row.cost_center },
    { key: 'description', header: c('description'), type: 'text', value: (row) => row.description },
    { key: 'currency', header: c('currency'), type: 'code', value: (row) => row.currency },
    { key: 'rate', header: c('rate'), type: 'code', value: (row) => row.rate },
    { key: 'debit', header: c('debit'), type: 'money', value: (row) => row.debit },
    { key: 'credit', header: c('credit'), type: 'money', value: (row) => row.credit },
    { key: 'baseDebit', header: c('baseDebit'), type: 'money', value: (row) => row.base_debit },
    { key: 'baseCredit', header: c('baseCredit'), type: 'money', value: (row) => row.base_credit },
  ];

  const message = failed ? (
    <Alert.Root role='alert' variant='lighter' status='error' size='small'>
      <Alert.Icon as={RiErrorWarningLine} />
      {d('locked')}
    </Alert.Root>
  ) : (
    readOnly && (
      <Alert.Root variant='lighter' status='information' size='small'>
        {d('readOnly')}
      </Alert.Root>
    )
  );

  return (
    <DocumentFormPage
      header={
        <>
          <DevHeader title={fresh ? c('newTitle') : c('title')} />
          {!fresh && <StatusWord status='draft' label={c('draft')} />}
        </>
      }
      unsaved={state === 'unsaved'}
      main={
        !readOnly && (
          <Button.Root type='button' variant='primary' mode='filled' size='small' disabled={saving}>
            {d('post')}
          </Button.Root>
        )
      }
      actions={
        !readOnly && (
          <>
            <Button.Root type='submit' variant='neutral' mode='stroke' size='small' disabled={saving} aria-busy={saving}>
              {saving ? d('saving') : d('saveDraft')}
            </Button.Root>
            <CompactButton.Root type='button' variant='stroke' size='large' aria-label={d('more')}>
              <CompactButton.Icon as={RiMore2Fill} />
            </CompactButton.Root>
          </>
        )
      }
      message={message}
      onSubmit={(event) => event.preventDefault()}
      shortcuts={readOnly || saving ? undefined : { save: () => {}, post: () => {} }}
      fields={
        <fieldset disabled={saving || readOnly} className='contents'>
          <TextField
            id='dev-entry-date'
            label={c('date')}
            ltr
            defaultValue={fresh ? '' : formatDate(journalEntry.entry_date)}
            error={failed ? d('lockedField') : undefined}
          />
          <ChoiceField id='dev-entry-branch' label={c('branch')} defaultValue='1' options={filterLists.branches.map((b): [string, string] => [String(b.id), b.name])} />
          <TextField id='dev-entry-reference' label={c('reference')} ltr defaultValue={fresh ? '' : journalEntry.reference} />
          <TextField id='dev-entry-description' label={c('entryDescription')} defaultValue={fresh ? '' : journalEntry.description} className='col-span-full' />
        </fieldset>
      }
      lines={
        <fieldset disabled={saving} className='flex min-w-0 flex-col gap-3'>
          <PlaceholderTable
            caption={c('lines')}
            columns={columns}
            rows={lines}
            rowEndHeader={c('lineActions')}
            rowEnd={
              readOnly
                ? undefined
                : (row) => (
                    <CompactButton.Root type='button' variant='ghost' size='large' aria-label={d('lineMenu', { n: row.id })}>
                      <CompactButton.Icon as={RiMore2Fill} />
                    </CompactButton.Root>
                  )
            }
          />
          {!readOnly && (
            <div>
              <Button.Root type='button' variant='neutral' mode='ghost' size='small'>
                <Button.Icon as={RiAddLine} />
                {d('addLine')}
              </Button.Root>
            </div>
          )}
        </fieldset>
      }
      totals={
        <PlaceholderTotals
          label={c('totals')}
          rows={[
            [c('totalDebit'), totals.total_debit],
            [c('totalCredit'), totals.total_credit],
          ]}
          difference={{ label: c('difference'), value: totals.difference, zero: totals.balanced }}
          unbalanced={c('unbalanced')}
        />
      }
    />
  );
}

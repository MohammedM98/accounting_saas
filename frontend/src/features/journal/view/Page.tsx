import { RiArrowLeftRightLine, RiFilePdf2Line, RiHistoryLine, RiInformationLine, RiPencilLine } from '@remixicon/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams } from 'react-router';
import { ErrorPage } from '@/app/errors/ErrorPage';
import { DocText } from '@/components/shared/doc-text';
import { WholeTable } from '@/components/shared/data-table/whole-table';
import { DocumentViewPage, InfoGrid } from '@/components/shared/layout/document-view-page';
import { PageHeader } from '@/components/shared/page-header';
import { StateBlock } from '@/components/shared/state-block';
import { StatusBadge } from '@/components/shared/status-badge';
import { toast } from '@/components/shared/toast';
import * as Alert from '@/components/ui/alert';
import * as Button from '@/components/ui/button';
import * as LinkButton from '@/components/ui/link-button';
import { ApiError } from '@/lib/api';
import { lastDays } from '@/lib/date';
import { useCan, useMe, type Ability } from '@/lib/permissions';
import { useJournalEntry, type JournalLine } from '../form/api';
import { downloadEntryPdf, type EntryView } from './api';
import { accountName, EntrySheet, EntryTotals, entryInfo, lineColumns, useBase } from './Print';
import { ReverseDialog } from './ReverseDialog';

// S2-07 Journal entry view and print (docs/screens/S2.md, PK-05-P4-04) on DocumentViewPage, the pattern
// every document view copies (conventions C6): the number (or "مسودة") with its StatusBadge; "PDF",
// "عكس القيد" and "تعديل" as the API's `can` allows them, "طباعة", "السجل" for `audit.view`; the banners
// of a reversed entry, a reversing one and a document's; the information; the lines, each account opening
// its ledger (S2-09) for the entry's date; the totals of the entry's head. Printing (the button or Ctrl+P)
// prints the sheet of `Print.tsx`, which sits in the page out of sight. Nothing is calculated here.

/** The view of a document that made an entry, by `source_type`, and the ability that opens it. */
const SOURCES: Record<string, { path: string; ability: Ability }> = {
  invoices: { path: '/invoices', ability: 'invoices.view' },
  vouchers: { path: '/vouchers', ability: 'vouchers.view' },
  fiscal_years: { path: '/fiscal-years', ability: 'periods.manage' },
};

export function JournalViewPage() {
  const { t } = useTranslation();
  const { id } = useParams();
  const entry = useJournalEntry(id);
  if (entry.error) return <ErrorPage error={entry.error} onRetry={() => void entry.refetch()} retrying={entry.isFetching} />;
  if (!entry.data) {
    return (
      <div className='flex flex-col gap-4'>
        <PageHeader title={t('journal.view.printTitle')} />
        <StateBlock state='loading' shape='document' />
      </div>
    );
  }
  return <EntryBody key={entry.data.id} entry={entry.data as EntryView} />;
}

function EntryBody({ entry }: { entry: EntryView }) {
  const { t } = useTranslation();
  const can = useCan();
  const me = useMe().data;
  const base = useBase();
  const navigate = useNavigate();
  const [reversing, setReversing] = useState(false);
  const [downloading, setDownloading] = useState(false);

  const pdf = async () => {
    if (downloading) return;
    setDownloading(true);
    try {
      await downloadEntryPdf(entry.id);
    } catch (error) {
      toast.show({ message: (error instanceof ApiError && error.status !== 0 && error.message) || t('journal.view.pdfFailed'), tone: 'warning' });
    } finally {
      setDownloading(false);
    }
  };

  const mayReverse = entry.can.reverse && can('journal.reverse');
  const mayEdit = entry.status === 'draft' && entry.can.update && can('journal.create');
  const ledger = can('reports.view');
  const history = new URLSearchParams({ auditable_type: 'journal_entries', auditable_id: String(entry.id) });
  if (entry.number) history.set('label', entry.number);

  const source = entry.source_type ? SOURCES[entry.source_type] : undefined;
  // A document's own entry is named by its type ("فاتورة مبيعات") and reversed from that document; a reversal a
  // document made (a cancelled voucher) is named by the document's table and says nothing of reversing.
  const reversal = entry.type === 'reversal';
  const sourceName = [t(reversal ? `journal.view.sources.${entry.source_type}` : `journal.types.${entry.type}`), entry.source_number].filter(Boolean).join(' ');
  const banners = [
    entry.reversed_by && <Banner key='by' text={t('journal.view.reversedBy')} to={`/journal-entries/${entry.reversed_by.id}`} link={entry.reversed_by.number} />,
    entry.reversal_of && <Banner key='of' text={t('journal.view.reversalOf')} to={`/journal-entries/${entry.reversal_of.id}`} link={entry.reversal_of.number} />,
    entry.source_type && (
      <Banner
        key='source'
        text={t('journal.view.sourceBefore')}
        to={source && entry.source_id !== null && can(source.ability) ? `${source.path}/${entry.source_id}` : undefined}
        link={sourceName}
        after={reversal ? undefined : t('journal.view.sourceAfter')}
      />
    ),
  ].filter(Boolean);

  // Each account opens its ledger (S2-09) for the entry's date, for `reports.view`.
  const account = (line: JournalLine) => {
    if (!ledger) return accountName(line);
    const query = new URLSearchParams({ account_id: String(line.account.id), date_from: entry.entry_date, date_to: entry.entry_date });
    return (
      <LinkButton.Root asChild variant='primary' size='medium' underline>
        <Link to={`/reports/general-ledger?${query}`}>{accountName(line)}</Link>
      </LinkButton.Root>
    );
  };
  const columns = lineColumns(entry, t, base, account);

  return (
    <>
      <DocumentViewPage
        header={<PageHeader title={entry.number ? t('journal.view.title', { number: entry.number }) : t('journal.view.draftTitle')} status={<StatusBadge kind='entry' state={entry.status} />} />}
        actions={
          <>
            <Button.Root type='button' variant='neutral' mode='stroke' size='small' disabled={downloading} aria-busy={downloading || undefined} onClick={() => void pdf()}>
              <Button.Icon as={RiFilePdf2Line} />
              PDF
            </Button.Root>
            {mayReverse && (
              <Button.Root type='button' variant='neutral' mode='stroke' size='small' onClick={() => setReversing(true)}>
                <Button.Icon as={RiArrowLeftRightLine} />
                {t('journal.view.reverse')}
              </Button.Root>
            )}
            {mayEdit && (
              <Button.Root asChild variant='neutral' mode='stroke' size='small'>
                <Link to={`/journal-entries/${entry.id}/edit`}>
                  <Button.Icon as={RiPencilLine} />
                  {t('journal.list.edit')}
                </Link>
              </Button.Root>
            )}
          </>
        }
        onPrint={() => window.print()}
        history={
          can('audit.view') && (
            <Button.Root asChild variant='neutral' mode='ghost' size='small'>
              <Link to={`/audit-log?${history}`}>
                <Button.Icon as={RiHistoryLine} />
                {t('journal.view.history')}
              </Link>
            </Button.Root>
          )
        }
        banners={banners.length > 0 && banners}
        info={<InfoGrid items={entryInfo(entry, t)} />}
        lines={<WholeTable<Row> label={t('journal.view.lines')} rows={entry.lines.map((line) => ({ ...line, id: line.line_no }))} columns={columns} empty={t('journal.view.noLines')} />}
        totals={<EntryTotals entry={entry} />}
        sheet={<EntrySheet entry={entry} />}
      />
      {reversing && (
        <ReverseDialog
          entry={entry}
          // Today in the company's time zone, as S2-06 proposes it.
          today={me?.company ? lastDays(1, me.company.timezone).to : ''}
          onClose={() => setReversing(false)}
          onReversed={(made) => {
            toast.show({ message: t('journal.view.reversed', { number: made.number }) });
            void navigate(`/journal-entries/${made.id}`);
          }}
        />
      )}
    </>
  );
}

type Row = JournalLine & { id: number };

/** A banner of part 1.2: its words, then the number as a link (plain when the user may not open it), after its document's name if it has one. */
function Banner({ text, to, link, after }: { text: string; to?: string; link: string; after?: string }) {
  return (
    <Alert.Root variant='lighter' status='information' size='small'>
      <Alert.Icon as={RiInformationLine} />
      <span>
        {text}{' '}
        {to ? (
          <LinkButton.Root asChild variant='black' size='medium' underline>
            <Link to={to}>
              <bdi>{link}</bdi>
            </Link>
          </LinkButton.Root>
        ) : (
          <bdi>
            <DocText>{link}</DocText>
          </bdi>
        )}
        {after}
      </span>
    </Alert.Root>
  );
}

import type { ReactNode } from 'react';
import type { TFunction } from 'i18next';
import { useTranslation } from 'react-i18next';
import { useParams } from 'react-router';
import { ErrorPage } from '@/app/errors/ErrorPage';
import { BASE_PLACES } from '@/components/shared/data-table/columns';
import { InfoGrid, type InfoItem } from '@/components/shared/layout/document-view-page';
import { PrintLayout, PrintSignatures, PrintTable, type PrintColumn } from '@/components/shared/print-layout';
import { StateBlock } from '@/components/shared/state-block';
import { StatusBadge } from '@/components/shared/status-badge';
import { TotalsPanel } from '@/components/shared/totals-panel';
import { formatDate, formatMoment } from '@/lib/date';
import { formatMoney, type Money } from '@/lib/money';
import { useMe } from '@/lib/permissions';
import { useJournalEntry, type JournalLine } from '../form/api';
import type { EntryView } from './api';

// The print layout of S2-07 (`/journal-entries/:id/print`, and the sheet the view prints): the company
// header of PrintLayout, "قيد يومية" with the number, date and status, the information, the lines, the
// totals of the entry's head and three signature lines. No button, banner or link is printed. The
// helpers here are the view's too, so the screen and the sheet show the same words and figures.

/** The base currency's code and places: `GET /me` names it by its code. */
export function useBase() {
  const code = useMe().data?.company?.base_currency_code ?? '';
  // An unknown one shows the API's four places, as DataTable does.
  return { code, decimal_places: BASE_PLACES[code] ?? 4 };
}

/** One side of a line: empty when the API gives none or zero (a posted line has one side). */
export function side(amount: Money | null, places: number) {
  return amount !== null && /[1-9]/.test(amount) ? formatMoney(amount, places) : '';
}

/** `1.25000000` as `1.25`: the rate as the API stored it, its trailing zeros dropped. */
export function rate(value: string | null) {
  return value ? value.replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '') : '';
}

const num = (value: string) => <bdi dir='ltr'>{value}</bdi>;

/** The information grid of part 1.3; the API gives the creator's name, not the moment. */
export function entryInfo(entry: EntryView, t: TFunction): InfoItem[] {
  const who = (name: string | null | undefined, at?: string | null) =>
    name ? (
      <>
        <bdi>{name}</bdi>
        {at && <> · {num(formatMoment(at))}</>}
      </>
    ) : null;
  return [
    { key: 'date', label: t('journal.view.date'), value: num(formatDate(entry.entry_date)) },
    { key: 'period', label: t('journal.view.period'), value: entry.period?.name },
    { key: 'year', label: t('journal.view.year'), value: entry.fiscal_year && num(entry.fiscal_year.name) },
    { key: 'type', label: t('journal.view.type'), value: t(`journal.types.${entry.type}`) },
    { key: 'branch', label: t('journal.view.branch'), value: entry.branch?.name },
    { key: 'reference', label: t('journal.view.reference'), value: entry.reference && num(entry.reference) },
    { key: 'description', label: t('journal.view.description'), value: entry.description, wide: true },
    { key: 'created', label: t('journal.view.createdBy'), value: who(entry.created_by.name) },
    { key: 'posted', label: t('journal.view.postedBy'), value: who(entry.posted_by?.name, entry.posted_at) },
  ];
}

/** The totals of the entry's head (R-01); a draft has none yet. */
export function EntryTotals({ entry }: { entry: EntryView }) {
  const base = useBase();
  return (
    <TotalsPanel
      caption='journal.view.totals'
      rows={[
        { label: 'journal.form.totalDebit', amount: entry.total_debit, currency: base, emphasis: 'total' },
        { label: 'journal.form.totalCredit', amount: entry.total_credit, currency: base, emphasis: 'total' },
      ]}
    />
  );
}

/** The lines of the view and of the sheet, in the order of part 2. A base-currency line has no rate to show (as S2-06). */
export function lineColumns(entry: EntryView, t: TFunction, base: { code: string; decimal_places: number }, account: (line: JournalLine) => ReactNode = accountName): PrintColumn<JournalLine>[] {
  return [
    { key: 'no', header: '#', numeric: true, cell: (line) => line.line_no },
    { key: 'account', header: t('journal.form.account'), cell: account },
    { key: 'partner', header: t('journal.form.partner'), cell: (line) => line.partner?.name ?? '—' },
    { key: 'costCenter', header: t('journal.form.costCenter'), cell: (line) => line.cost_center?.name ?? '—' },
    { key: 'description', header: t('journal.form.lineDescription'), cell: (line) => line.description ?? entry.description },
    { key: 'currency', header: t('journal.form.currency'), numeric: true, cell: (line) => line.currency.code },
    { key: 'rate', header: t('journal.form.rate'), numeric: true, cell: (line) => (line.currency.code === base.code ? '' : rate(line.exchange_rate)) },
    { key: 'debit', header: t('journal.form.debit'), numeric: true, cell: (line) => side(line.debit, line.currency.decimal_places) },
    { key: 'credit', header: t('journal.form.credit'), numeric: true, cell: (line) => side(line.credit, line.currency.decimal_places) },
    { key: 'baseDebit', header: t('journal.form.baseDebit'), numeric: true, cell: (line) => side(line.base_debit, base.decimal_places) },
    { key: 'baseCredit', header: t('journal.form.baseCredit'), numeric: true, cell: (line) => side(line.base_credit, base.decimal_places) },
  ];
}

/** The account as the code, then the name. */
export function accountName(line: JournalLine) {
  return (
    <>
      <bdi dir='ltr'>{line.account.code}</bdi> {line.account.name_ar}
    </>
  );
}

/** The sheet itself, on the A4 frame of PrintLayout. */
export function EntrySheet({ entry }: { entry: EntryView }) {
  const { t } = useTranslation();
  const base = useBase();
  // Paper has the partner column only when a line names a party (decision 157), as the PDF.
  const columns = lineColumns(entry, t, base).filter((column) => column.key !== 'partner' || entry.lines.some((line) => line.partner));
  return (
    <PrintLayout
      title={t('journal.view.printTitle')}
      number={entry.number}
      status={
        // The number, the date and the status (part 1).
        <span>
          <bdi dir='ltr'>{formatDate(entry.entry_date)}</bdi> <StatusBadge kind='entry' state={entry.status} />
        </span>
      }
      footer={<PrintSignatures names={['prepared', 'posted', 'approved'].map((key) => t(`journal.view.sign.${key}`))} />}
    >
      <InfoGrid items={entryInfo(entry, t)} />
      <PrintTable label={t('journal.view.lines')} columns={columns} rows={entry.lines} rowKey={(line) => line.line_no} />
      <div className='flex justify-end'>
        <div className='w-full max-w-xs'>
          <EntryTotals entry={entry} />
        </div>
      </div>
    </PrintLayout>
  );
}

/** `/journal-entries/:id/print`: the sheet alone; the browser's print (Ctrl+P) prints it. */
export function JournalPrintPage() {
  const { id } = useParams();
  const entry = useJournalEntry(id);
  if (entry.error) return <ErrorPage error={entry.error} onRetry={() => void entry.refetch()} retrying={entry.isFetching} />;
  if (!entry.data) return <StateBlock state='loading' shape='document' />;
  return <EntrySheet entry={entry.data as EntryView} />;
}

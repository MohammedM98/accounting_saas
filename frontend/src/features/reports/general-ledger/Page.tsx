import { RiFileExcel2Line, RiFilePdf2Line, RiPrinterLine } from '@remixicon/react';
import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { useShellDefaults } from '@/app/layout/AppShell';
import { DataTable, type ReportMeta } from '@/components/shared/data-table/data-table';
import { ReportPage } from '@/components/shared/layout/report-page';
import { StatsStripSkeleton } from '@/components/shared/layout/stats-strip';
import { PageHeader } from '@/components/shared/page-header';
import { StateBlock } from '@/components/shared/state-block';
import { toast } from '@/components/shared/toast';
import { useActiveBranches } from '@/features/branches/api';
import { ApiError } from '@/lib/api';
import { lastDays, thisMonth } from '@/lib/date';
import { useCan, useMe } from '@/lib/permissions';
import { AccountStrip } from './AccountStrip';
import { exportLedger, LEDGER_ENDPOINT, ledgerQueryKey, printLedger, useYearPeriods, type LedgerLine, type LedgerMeta } from './api';
import { ledgerColumns } from './columns';
import { LedgerBar, type LedgerChoices } from './ReportBar';

// S2-09 General ledger (docs/screens/S2.md), the pattern screen of every report (conventions C6), on
// ReportPage: PageHeader ("طباعة", "Excel", "PDF"), the report bar, the account strip, the lines with
// the opening row, the running balance and the closing row, and the pager. The address holds the shown
// report (`account_id`, `date_from`, `date_to`, `branch_id`, `cost_center_id`, `partner_id`), so a ledger can be
// reloaded and shared, and S2-07 links to it; the bar's choices stay the screen's own until "عرض"
// writes them there, so nothing reloads while the user is still choosing. The screen calculates
// nothing and works out no date: every balance and figure is the API's, the quick choices' dates
// are the server's periods, the shell's year and the date helpers of lib/date.

const CHOICES = ['account_id', 'date_from', 'date_to', 'branch_id', 'cost_center_id', 'partner_id'] as const;
const LINES_PER_PAGE = 100;

/** The field's own message of a 422 (the export's line limit), else the server's message. */
function refusal(error: unknown): string | undefined {
  if (!(error instanceof ApiError) || error.status === 0) return undefined;
  return Object.values(error.errors)[0]?.[0] || error.message || undefined;
}

export function GeneralLedgerPage() {
  const { t } = useTranslation();
  const can = useCan();
  const me = useMe().data;
  const shell = useShellDefaults();
  const branches = useActiveBranches();
  const periods = useYearPeriods(shell.yearId);
  const queryClient = useQueryClient();
  const [address, setAddress] = useSearchParams();

  // The report shown: the address's choices, once it names an account and a range.
  const inAddress = Object.fromEntries(CHOICES.map((name) => [name, address.get(name) ?? ''])) as LedgerChoices;
  const shown = inAddress.account_id && inAddress.date_from && inAddress.date_to ? inAddress : null;
  const filters = Object.fromEntries(shown ? CHOICES.filter((name) => shown[name] !== '').map((name) => [`filter[${name}]`, shown[name]]) : []);

  // The bar's choices: the shown report's, else the shell's year and branch (S2-09 part 6); then what the
  // user changed, kept until the address changes ("عرض", or a link to another ledger).
  const addressKey = address.toString();
  const [edits, setEdits] = useState<{ key: string; values: Partial<LedgerChoices> }>({ key: addressKey, values: {} });
  const changes = edits.key === addressKey ? edits.values : {};
  const start: LedgerChoices = shown ?? {
    ...inAddress,
    date_from: inAddress.date_from || shell.filters['filter[date_from]'] || '',
    date_to: inAddress.date_to || shell.filters['filter[date_to]'] || '',
    branch_id: inAddress.branch_id || (shell.branchId === null ? '' : String(shell.branchId)),
  };
  const choices = { ...start, ...changes };
  const change = (next: Partial<LedgerChoices>) => {
    setEdits({ key: addressKey, values: { ...changes, ...next } });
    setMissing({ key: addressKey, names: {} });
  };

  // What "عرض" found missing before asking, and what the server refused of the shown report.
  const [missing, setMissing] = useState<{ key: string; names: Partial<Record<keyof LedgerChoices, string>> }>({ key: addressKey, names: {} });
  const [refused, setRefused] = useState<Record<string, string[]> | null>(null);
  // Kept until the address changes, as the edits are.
  const errors: Partial<Record<keyof LedgerChoices, string>> = missing.key === addressKey ? { ...missing.names } : {};
  for (const name of CHOICES) {
    const message = refused?.[`filter.${name}`]?.[0];
    if (message && !(name in changes)) errors[name] = message;
  }

  const apply = () => {
    if (!choices.account_id || !choices.date_from || !choices.date_to) {
      setMissing({
        key: addressKey,
        names: {
          account_id: choices.account_id ? undefined : t('reports.ledger.accountRequired'),
          date_to: choices.date_from && choices.date_to ? undefined : t('reports.ledger.rangeRequired'),
        },
      });
      return;
    }
    const next = new URLSearchParams(CHOICES.filter((name) => choices[name] !== '').map((name) => [name, choices[name]]));
    // The same choices again ask the server again: the books may have moved since.
    if (next.toString() === addressKey) void queryClient.invalidateQueries({ queryKey: ledgerQueryKey });
    else setAddress(next);
  };

  // The strip's figures, from the table's answer.
  const [answer, setAnswer] = useState<{ meta: LedgerMeta | null; loading: boolean }>({ meta: null, loading: false });

  // The quick choices' dates: the calendar month of today, the server's period that holds today in the
  // shell's year, and the shell's year itself.
  const timeZone = me?.company?.timezone;
  const today = timeZone ? lastDays(1, timeZone).to : null;
  const period = today ? periods.data?.data.find((p) => p.start_date <= today && today <= p.end_date) : undefined;
  const year = shell.filters['filter[date_from]'] && shell.filters['filter[date_to]'] ? { from: shell.filters['filter[date_from]'], to: shell.filters['filter[date_to]'] } : null;
  const quick = {
    month: timeZone ? thisMonth(timeZone) : null,
    period: period ? { from: period.start_date, to: period.end_date } : null,
    year,
  };

  const [busy, setBusy] = useState(false);
  const file = async (run: () => Promise<void>) => {
    if (busy || !shown) return;
    setBusy(true);
    try {
      await run();
    } catch (error) {
      toast.show({ message: refusal(error) ?? t('reports.ledger.fileFailed'), tone: 'warning' });
    } finally {
      setBusy(false);
    }
  };
  const print = () => file(() => printLedger(filters));

  // Ctrl+P opens the PDF for printing (part 7): the browser's own print would hold one page of lines.
  const printKey = useRef(print);
  useEffect(() => {
    printKey.current = print;
  });
  const printable = shown !== null;
  useEffect(() => {
    if (!printable) return;
    const onKey = (event: KeyboardEvent) => {
      if (!(event.ctrlKey || event.metaKey) || event.altKey || event.shiftKey || (event.code !== 'KeyP' && event.key.toLowerCase() !== 'p')) return;
      event.preventDefault();
      void printKey.current();
    };
    document.addEventListener('keydown', onKey);
    return () => document.removeEventListener('keydown', onKey);
  }, [printable]);

  const fileOff = !shown || busy;

  return (
    <ReportPage
      header={
        <PageHeader
          title={t('reports.ledger.title')}
          actions={[
            { label: t('reports.ledger.print'), icon: RiPrinterLine, onClick: () => void print(), disabled: fileOff },
            { label: 'Excel', icon: RiFileExcel2Line, onClick: () => void file(() => exportLedger(filters, 'xlsx')), disabled: fileOff },
            { label: 'PDF', icon: RiFilePdf2Line, onClick: () => void file(() => exportLedger(filters, 'pdf')), disabled: fileOff },
          ]}
        />
      }
      filters={<LedgerBar value={choices} onChange={change} quick={quick} branches={branches.data ?? []} errors={errors} />}
      onApply={apply}
      refusal={Object.values(errors).find(Boolean)}
      applying={Boolean(shown) && answer.loading}
      strip={shown && (answer.meta ? <AccountStrip meta={answer.meta} /> : answer.loading && <StatsStripSkeleton title />)}
      table={
        shown ? (
          <DataTable<LedgerLine>
            caption='reports.ledger.caption'
            columns={ledgerColumns(can('journal.view'))}
            source={{ queryKey: ledgerQueryKey, endpoint: LEDGER_ENDPOINT, params: filters }}
            perPage={LINES_PER_PAGE}
            rowHref={can('journal.view') ? (line) => `/journal-entries/${line.journal_entry_id}` : undefined}
            onFilterRefused={setRefused}
            report={{
              id: (line) => `${line.journal_entry_id}-${line.line_no}`,
              before: (meta, first) => {
                const m = meta as ReportMeta & LedgerMeta;
                return first
                  ? { label: t('reports.ledger.opening'), values: { balance: m.opening_balance, balance_side: m.opening_side } }
                  : { label: t('reports.ledger.pageOpening'), values: { balance: m.page_opening_balance, balance_side: m.page_opening_side } };
              },
              after: (meta) => {
                const m = meta as ReportMeta & LedgerMeta;
                return { label: t('reports.ledger.closing'), values: { balance: m.closing_balance, balance_side: m.closing_side } };
              },
              onMeta: (meta, loading) => setAnswer({ meta: meta as (ReportMeta & LedgerMeta) | null, loading }),
            }}
            empty={{ text: 'reports.ledger.noLines' }}
          />
        ) : (
          <StateBlock state='empty' text={t('reports.ledger.choose')} />
        )
      }
    />
  );
}

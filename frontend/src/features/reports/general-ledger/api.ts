import { useQuery } from '@tanstack/react-query';
import { periodsQueryKey, type Period } from '@/features/fiscal-years/api';
import { api } from '@/lib/api';
import type { Money } from '@/lib/money';

// The calls of S2-09 part 5. The page of lines is DataTable's (`GET /api/v1/reports/general-ledger`,
// paged by the server, its running balances and the strip's figures in the answer); the file of every
// line is the export's, which "طباعة" prints. The periods of the shell's year give "هذه الفترة".

export type Side = 'debit' | 'credit' | null;

/** A line of the ledger as the API gives it; `id` is the screen's own key of the line (DataTable's). */
export type LedgerLine = {
  id: string;
  journal_entry_id: number;
  line_no: number;
  entry_date: string;
  number: string;
  description: string;
  partner: { id: number; name: string } | null;
  cost_center: { id: number; code: string; name: string } | null;
  base_debit: Money;
  base_credit: Money;
  balance: Money;
  balance_side: Side;
};

/** The answer's meta: every figure calculated by the server. */
export type LedgerMeta = {
  page: number;
  per_page: number;
  total: number;
  currency_code: string;
  account: { id: number; code: string; name_ar: string; type: string; normal_balance: string; is_group: boolean };
  opening_balance: Money;
  opening_side: Side;
  period_debit: Money;
  period_credit: Money;
  closing_balance: Money;
  closing_side: Side;
  page_opening_balance: Money;
  page_opening_side: Side;
};

export const ledgerQueryKey = ['general-ledger'] as const;
export const LEDGER_ENDPOINT = '/api/v1/reports/general-ledger';

/** The file of every line of the shown report (at most 10,000 in Excel, 5,000 in the PDF: validation_failed past them). */
export function exportLedger(filters: Record<string, string>, format: 'xlsx' | 'pdf') {
  return api.download(`${LEDGER_ENDPOINT}/export?${new URLSearchParams({ format, ...filters })}`);
}

/** The PDF of the shown report, opened for printing (screens S2, point 10). */
export function printLedger(filters: Record<string, string>) {
  return api.print(`${LEDGER_ENDPOINT}/export?${new URLSearchParams({ format: 'pdf', ...filters })}`);
}

/** The periods of a year (at most 12), read on reports.view: "هذه الفترة" is the one that holds today. */
export function useYearPeriods(yearId: number | null) {
  return useQuery({
    queryKey: [...periodsQueryKey, 'year', yearId],
    queryFn: () => api.get<{ data: Period[] }>(`/api/v1/periods?${new URLSearchParams({ 'filter[fiscal_year_id]': String(yearId) })}`),
    enabled: yearId !== null,
    staleTime: 60_000,
  });
}

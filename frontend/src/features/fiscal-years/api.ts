import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { accountsQueryKey } from '@/features/accounts/tree/api';
import { journalEntriesQueryKey } from '@/features/journal/list/api';

// The calls of S2-04 part 5. The years are few: one read of all of them, newest first, serves the
// shell's year switch, the numbering tab's select, the chosen year of the end pane and `meta.next_year`
// (decision 82); the years table is DataTable's own read. The periods of a year come whole (at most 12).
// Every write marks both stale; a year's write also the numbering series it makes or deletes.

export type FiscalYear = {
  id: number;
  name: string;
  start_date: string;
  end_date: string;
  status: 'open' | 'closed';
  closed_at: string | null;
  closed_by: { id: number; name: string | null } | null;
  closing_entry: { id: number; number: string } | null;
};

/** The new-year dialog's defaults, worked out by the server; `name` is empty when no proposal is free (decision 87). */
export type NextYear = { name: string; start_date: string; end_date: string };

export type Period = {
  id: number;
  fiscal_year_id: number;
  number: number;
  name: string;
  start_date: string;
  end_date: string;
  status: 'open' | 'locked';
  locked_at: string | null;
  locked_by: { id: number; name: string | null } | null;
  drafts_count: number;
};

export const fiscalYearsQueryKey = ['fiscal-years'] as const;
export const periodsQueryKey = ['periods'] as const;

/** Every year of the company, newest first, with `meta.next_year`. */
export function useFiscalYears(enabled = true) {
  return useQuery({
    queryKey: [...fiscalYearsQueryKey, 'all'],
    queryFn: () => api.get<{ data: FiscalYear[]; meta: { next_year: NextYear } }>('/api/v1/fiscal-years?per_page=100'),
    enabled,
  });
}

const refresh = (queryClient: ReturnType<typeof useQueryClient>) =>
  Promise.all([
    queryClient.invalidateQueries({ queryKey: fiscalYearsQueryKey }),
    queryClient.invalidateQueries({ queryKey: periodsQueryKey }),
    queryClient.invalidateQueries({ queryKey: ['document-sequences'] }),
  ]);

/** `POST /api/v1/fiscal-years`: the year with its periods and series. */
export function useCreateYear() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (values: NextYear) => api.post<{ data: FiscalYear }>('/api/v1/fiscal-years', values),
    onSuccess: () => refresh(queryClient),
  });
}

/** `DELETE /api/v1/fiscal-years/{id}`; `has_history` when anything points at it (decision 86). */
export function useDeleteYear() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (year: FiscalYear) => api.delete(`/api/v1/fiscal-years/${year.id}`),
    onSuccess: () => refresh(queryClient),
  });
}

/** `GET /api/v1/fiscal-years/{id}/close-preview` (V-07, decision 127): the checks, the result and `can_close`; writes nothing. */
export type ClosePreview = {
  all_periods_locked: boolean;
  open_periods: string[];
  earlier_open_year: { id: number; name: string } | null;
  trial_balance_difference: string;
  net_result: string;
  lines_count: number;
  can_close: boolean;
};

/** The preview, read afresh each time the dialog opens: the books may have moved. */
export function useClosePreview(year: FiscalYear) {
  return useQuery({
    queryKey: ['close-preview', year.id],
    queryFn: () => api.get<{ data: ClosePreview }>(`/api/v1/fiscal-years/${year.id}/close-preview`).then((answer) => answer.data),
    gcTime: 0,
  });
}

/** `POST /api/v1/fiscal-years/{id}/close`: the year with its closing entry, or 409 `year_close_blocked`. */
export function useCloseYear() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (year: FiscalYear) => api.post<{ data: FiscalYear }>(`/api/v1/fiscal-years/${year.id}/close`),
    // A refusal means the preview was behind the server: it is read again, so the dialog names what failed.
    onError: () => queryClient.invalidateQueries({ queryKey: ['close-preview'] }),
    // The closing entry is in the journal and moves the balances.
    onSuccess: () => Promise.all([journalEntriesQueryKey, accountsQueryKey].map((queryKey) => queryClient.invalidateQueries({ queryKey }))),
    onSettled: () => refresh(queryClient),
  });
}

/** `POST /api/v1/periods/{id}/lock` or `/unlock`; `period_lock_order` out of order (V-06). */
export function usePeriodLock() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ period, lock }: { period: Period; lock: boolean }) => api.post<{ data: Period }>(`/api/v1/periods/${period.id}/${lock ? 'lock' : 'unlock'}`),
    // A refusal means the list was behind the server: read it again either way.
    onSettled: () => queryClient.invalidateQueries({ queryKey: periodsQueryKey }),
  });
}

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { accountsQueryKey } from '@/features/accounts/tree/api';
import type { Money } from '@/lib/money';
import { currenciesQueryKey, type Currency } from '@/features/currencies/api';
import { journalEntriesQueryKey } from '../list/api';
import type { EntryPayload } from './schema';

// The calls of S2-06 part 5 (decisions 118, 119). A draft's totals are null and its base amounts 0 until
// posting (R-06): the form shows the preview's. Every write marks the journal stale, so S2-05 reads again.

/** A line of `GET /api/v1/journal-entries/{id}`. */
export type JournalLine = {
  line_no: number;
  account: { id: number; code: string; name_ar: string; is_control: boolean };
  partner: { id: number; code: string; name: string } | null;
  cost_center: { id: number; code: string; name: string } | null;
  description: string | null;
  currency: { id: number; code: string; decimal_places: number };
  exchange_rate: string | null;
  debit: Money | null;
  credit: Money | null;
  base_debit: Money;
  base_credit: Money;
};

/** `GET /api/v1/journal-entries/{id}`, and the answer of `POST`, `PUT` and `…/post`. */
export type JournalEntry = {
  id: number;
  number: string | null;
  entry_date: string;
  type: string;
  status: 'draft' | 'posted' | 'reversed';
  description: string;
  reference: string | null;
  branch: { id: number; name: string } | null;
  can: { update: boolean; post: boolean; reverse: boolean; delete: boolean };
  lines: JournalLine[];
};

/** `POST /api/v1/journal-entries/preview`: every figure is the server's (C6). */
export type JournalPreview = {
  lines: { line_no: number; base_debit: Money; base_credit: Money }[];
  total_debit: Money;
  total_credit: Money;
  difference: Money;
  rounding_line: { base_debit: Money; base_credit: Money } | null;
  balanced: boolean;
  period: { id: number; name: string } | null;
};

export const entryQueryKey = (id: string) => [...journalEntriesQueryKey, 'one', id] as const;

/** One entry; another company's id answers 404. */
export function useJournalEntry(id: string | undefined) {
  return useQuery({
    queryKey: entryQueryKey(id ?? ''),
    queryFn: () => api.get<{ data: JournalEntry }>(`/api/v1/journal-entries/${id}`).then((answer) => answer.data),
    enabled: id !== undefined,
  });
}

/** The active currencies with their places and the base flag: the same call as S2-02's select. */
export function useEntryCurrencies() {
  return useQuery({
    queryKey: [...currenciesQueryKey, 'active'],
    queryFn: () => api.get<{ data: Currency[] }>('/api/v1/currencies?filter[is_active]=1&per_page=100'),
    select: (answer) => answer.data,
  });
}

/** `POST /api/v1/journal-entries`, or `PUT …/{id}`; both answer the entry. */
export function useSaveEntry(id: number | undefined) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (body: EntryPayload) =>
      (id === undefined ? api.post<{ data: JournalEntry }>('/api/v1/journal-entries', body) : api.put<{ data: JournalEntry }>(`/api/v1/journal-entries/${id}`, body)).then((answer) => answer.data),
    onSuccess: (saved) => {
      queryClient.setQueryData(entryQueryKey(String(saved.id)), saved);
      return queryClient.invalidateQueries({ queryKey: journalEntriesQueryKey });
    },
  });
}

/** `POST /api/v1/journal-entries/{id}/post`. */
export function usePostEntry() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (id: number) => api.post<{ data: JournalEntry }>(`/api/v1/journal-entries/${id}/post`).then((answer) => answer.data),
    onSettled: () => Promise.all([journalEntriesQueryKey, accountsQueryKey].map((queryKey) => queryClient.invalidateQueries({ queryKey }))),
  });
}

/** `DELETE /api/v1/journal-entries/{id}`: a draft only. */
export function useDeleteEntry() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (id: number) => api.delete(`/api/v1/journal-entries/${id}`),
    onSettled: () => queryClient.invalidateQueries({ queryKey: journalEntriesQueryKey }),
  });
}

/** The preview of what would be posted, for the posting confirmation's numbers; it writes nothing. */
export function usePostPreview(body: EntryPayload | null) {
  return useQuery({
    queryKey: [...journalEntriesQueryKey, 'preview', body],
    queryFn: () => api.post<{ data: JournalPreview }>('/api/v1/journal-entries/preview', body).then((answer) => answer.data),
    enabled: body !== null,
    gcTime: 0,
  });
}

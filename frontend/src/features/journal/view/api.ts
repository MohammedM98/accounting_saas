import { useMutation, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { accountsQueryKey } from '@/features/accounts/tree/api';
import type { Money } from '@/lib/money';
import type { JournalEntry } from '../form/api';
import { journalEntriesQueryKey } from '../list/api';

// The calls of S2-07 part 5: the entry is `GET /api/v1/journal-entries/{id}` (S2-06's `useJournalEntry`),
// with the head the view shows; the reversal and the PDF. Every figure is the server's (C6).

/** The head of `GET /api/v1/journal-entries/{id}` beyond what the form reads. */
export type EntryView = JournalEntry & {
  period: { id: number; name: string } | null;
  fiscal_year: { id: number; name: string } | null;
  source_type: string | null;
  source_id: number | null;
  source_number: string | null;
  reversal_of: { id: number; number: string } | null;
  reversed_by: { id: number; number: string } | null;
  total_debit: Money | null;
  total_credit: Money | null;
  created_by: { id: number; name: string | null };
  posted_by: { id: number; name: string | null } | null;
  posted_at: string | null;
};

export type ReverseBody = { entry_date: string; description: string };

/** `POST /api/v1/journal-entries/{id}/reverse`: answers the new reversing entry. */
export function useReverseEntry(id: number) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (body: ReverseBody) => api.post<{ data: EntryView }>(`/api/v1/journal-entries/${id}/reverse`, body),
    // The original is now reversed: the list and this entry read again.
    onSuccess: () => Promise.all([journalEntriesQueryKey, accountsQueryKey].map((queryKey) => queryClient.invalidateQueries({ queryKey }))),
  });
}

/** The print layout as a PDF file. */
export function downloadEntryPdf(id: number) {
  return api.download(`/api/v1/journal-entries/${id}/export?format=pdf`);
}

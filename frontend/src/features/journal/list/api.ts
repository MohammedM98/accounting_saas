import { useMutation, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';

// The calls of S2-05 part 5. The list itself is DataTable's (`GET /api/v1/journal-entries`, paged,
// sorted and filtered on the server, decision 119); after a draft is deleted the list is read again.

/** A row of `GET /api/v1/journal-entries`; a draft's number and totals are null (R-06, decision 118). */
export type JournalEntryRow = {
  id: number;
  number: string | null;
  entry_date: string;
  type: string;
  status: 'draft' | 'posted' | 'reversed';
  description: string;
  reference: string | null;
  total_debit: string | null;
  total_credit: string | null;
  lines_count: number;
  branch: { id: number; name: string } | null;
  created_by: { id: number; name: string | null };
  posted_at: string | null;
  source_type: string | null;
  source_id: number | null;
};

export const journalEntriesQueryKey = ['journal-entries'] as const;

/** `DELETE /api/v1/journal-entries/{id}`: a draft only (409 `entry_not_draft` otherwise). */
export function useDeleteDraft() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (entry: JournalEntryRow) => api.delete(`/api/v1/journal-entries/${entry.id}`),
    onSettled: () => queryClient.invalidateQueries({ queryKey: journalEntriesQueryKey }),
  });
}

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { partnersQueryKey, type PartnerRow } from '../list/api';
import type { PartnerValues } from './schema';

// The calls of S3-02 part 5. `GET /api/v1/partners/{id}` is the list's row with its balances as of
// today, plus `address`, `notes` and `has_postings` (a booked line names the party: its two accounts stay,
// V-17). A save marks the list stale, so S3-01 reads what the server holds.

export type PartnerRecord = PartnerRow & {
  address: string | null;
  notes: string | null;
  has_postings: boolean;
};

export const partnerQueryKey = (id: string) => [...partnersQueryKey, 'one', id] as const;

/** `GET /api/v1/partners/{id}`; a party of another company answers 404. */
export function usePartner(id: string | undefined) {
  return useQuery({
    queryKey: partnerQueryKey(id ?? ''),
    queryFn: () => api.get<{ data: PartnerRecord }>(`/api/v1/partners/${id}`),
    select: (answer) => answer.data,
    enabled: id !== undefined,
  });
}

/** `POST /api/v1/partners`, or `PUT /api/v1/partners/{id}`: the saved party. */
export function useSavePartner(id: string | undefined) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: async (values: PartnerValues) => (id === undefined ? await api.post<{ data: PartnerRecord }>('/api/v1/partners', values) : await api.put<{ data: PartnerRecord }>(`/api/v1/partners/${id}`, values)).data,
    onSuccess: () => queryClient.invalidateQueries({ queryKey: partnersQueryKey }),
  });
}

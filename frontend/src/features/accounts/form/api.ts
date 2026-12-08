import { useMutation, useQuery, useQueryClient, type QueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { accountsQueryKey, type Account } from '../tree/api';
import type { AccountValues } from './schema';

// The calls of S2-02 part 5. `GET /api/v1/accounts/{id}` is the list's row plus `parent`; `has_postings`
// joins with PK-05. A save marks every level of the tree stale, so S2-01 reads what the server holds.

export type AccountRecord = Omit<Account, 'path'> & { parent: { id: number; code: string; name_ar: string } | null };

/** A currency of the select (decision 88). */
export type CurrencyOption = { id: number; code: string; name_ar: string };

const accountQueryKey = (id: string) => [...accountsQueryKey, 'one', id] as const;

const readAccount = (id: string) => api.get<{ data: AccountRecord }>(`/api/v1/accounts/${id}`).then((answer) => answer.data);

/** `GET /api/v1/accounts/{id}`: the edited account, or the parent the address names. Another company's answers 404. */
export function useAccount(id: string | null | undefined) {
  return useQuery({ queryKey: accountQueryKey(id ?? ''), queryFn: () => readAccount(id!), enabled: Boolean(id) });
}

/** The company's active currencies, a few, in one call. */
export function useActiveCurrencies() {
  return useQuery({
    queryKey: ['currencies', 'active'],
    queryFn: () => api.get<{ data: CurrencyOption[] }>('/api/v1/currencies?filter[is_active]=1&per_page=100'),
    select: (answer) => answer.data,
  });
}

/** `POST /api/v1/accounts`, or `PUT /api/v1/accounts/{id}`; both answer the account. */
export function useSaveAccount(id: string | undefined) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (values: AccountValues) =>
      (id === undefined ? api.post<{ data: AccountRecord }>('/api/v1/accounts', values) : api.put<{ data: AccountRecord }>(`/api/v1/accounts/${id}`, values)).then((answer) => answer.data),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: accountsQueryKey }),
  });
}

/**
 * The ids of a saved account's parents, top first, for S2-01 to open, and whether one of them is
 * switched off (S2-01 then shows "الكل", where it is listed): one read per level up from its parent
 * (the chart is a few levels deep). A failed read gives the parents found so far.
 */
export async function parentsOf(queryClient: QueryClient, account: AccountRecord): Promise<{ ids: string[]; switchedOff: boolean }> {
  const ids: string[] = [];
  let switchedOff = false;
  let next = account.parent?.id ?? null;
  try {
    while (next !== null && !ids.includes(String(next))) {
      ids.unshift(String(next));
      const parent = await queryClient.fetchQuery({ queryKey: accountQueryKey(String(next)), queryFn: () => readAccount(String(next)) });
      switchedOff ||= !parent.is_active;
      next = parent.parent_id;
    }
  } catch {
    // The tree opens what is known; the account is still marked once its level shows.
  }
  return { ids, switchedOff };
}

import { useMutation, useQueryClient } from '@tanstack/react-query';
import type { TreeSpec } from '@/components/shared/data-table/data-table';
import { api } from '@/lib/api';

// The calls of S2-01 part 5. The tree is DataTable's (`GET /api/v1/accounts`, one level per call
// with `filter[parent_id]`, or a flat page of matches with `path` on a search); every write marks
// every level stale, so the tree shows what the server holds.

/** A row of `GET /api/v1/accounts`, with `include=balance` (S2-01 part 2). */
export type Account = {
  id: number;
  parent_id: number | null;
  code: string;
  name_ar: string;
  name_en: string | null;
  type: 'asset' | 'liability' | 'equity' | 'revenue' | 'expense';
  normal_balance: 'debit' | 'credit';
  is_group: boolean;
  level: number;
  currency: { id: number; code: string } | null;
  system_key: string | null;
  is_active: boolean;
  is_control: boolean;
  children_count?: number;
  /** The names of its parents, on a search's matches only. */
  path: string | null;
  /** The base balance of the account and its descendants as of `balance_date`, without sign; `0.0000` with no side. */
  balance: string;
  balance_side: 'debit' | 'credit' | null;
};

export const accountsQueryKey = ['accounts'] as const;

/** What S2-02 hands S2-01 with its return: the saved account's parents, top first, and the account. */
export type Reveal = Required<Pick<TreeSpec<Account>, 'open' | 'mark'>>;

export type AccountAction = 'deactivate' | 'activate' | 'delete';

/** The row menu's writes; `delete` answers `{"deleted": true}`, the others the account. */
export function useAccountAction() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ account, action }: { account: Account; action: AccountAction }) =>
      action === 'delete' ? api.delete(`/api/v1/accounts/${account.id}`) : api.post(`/api/v1/accounts/${account.id}/${action}`),
    onSettled: () => queryClient.invalidateQueries({ queryKey: accountsQueryKey }),
  });
}

import { useMutation, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import type { Money } from '@/lib/money';
import type { CashAccountValues } from './schema';

// The calls of S3-04 part 5. The list is DataTable's (`GET /api/v1/cash-accounts?include=balance`, paged,
// sorted and filtered on the server, with `meta.stats`); balances, totals and `in_use` are the API's
// (decision 142). Every write marks the list stale, so the badges, balances and strip show what the
// server holds.

export type AccountRef = { id: number; code: string; name_ar: string };

/** A row of `GET /api/v1/cash-accounts?include=balance`; `balance` is in the row's own currency, as of today. */
export type CashAccount = {
  id: number;
  type: 'cash' | 'bank';
  name: string;
  branch: { id: number; name: string } | null;
  account: AccountRef;
  currency: { id: number; code: string; decimal_places: number };
  bank_name: string | null;
  bank_branch: string | null;
  account_number: string | null;
  iban: string | null;
  is_active: boolean;
  in_use: boolean;
  balance: Money;
};

/** `meta` of the list: each figure is as of today, so its `previous` and `change` are null. */
export type CashAccountsMeta = {
  currency_code: string;
  stats?: Record<'cash_total' | 'bank_total' | 'cheques_in_hand_total', { value: Money }>;
};

export const cashAccountsQueryKey = ['cash-accounts'] as const;

/** `POST /api/v1/cash-accounts`, or `PUT /api/v1/cash-accounts/{id}` with the whole form. */
export function useSaveCashAccount(id: number | undefined) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (values: CashAccountValues) =>
      id === undefined ? api.post<{ data: CashAccount }>('/api/v1/cash-accounts', values) : api.put<{ data: CashAccount }>(`/api/v1/cash-accounts/${id}`, values),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: cashAccountsQueryKey }),
  });
}

export type CashAccountAction = 'deactivate' | 'activate' | 'delete';

/** The row menu's writes; `delete` answers `{"deleted": true}` or 409 `has_history`, the others the cash account. */
export function useCashAccountAction() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ box, action }: { box: CashAccount; action: CashAccountAction }) =>
      action === 'delete' ? api.delete(`/api/v1/cash-accounts/${box.id}`) : api.post(`/api/v1/cash-accounts/${box.id}/${action}`),
    onSettled: () => queryClient.invalidateQueries({ queryKey: cashAccountsQueryKey }),
  });
}

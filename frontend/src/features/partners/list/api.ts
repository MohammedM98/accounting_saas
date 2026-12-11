import { useMutation, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import type { Money } from '@/lib/money';

// The calls of S3-01 part 5. The list itself is DataTable's (`GET /api/v1/partners?include=balance`,
// paged, sorted and filtered on the server, with `meta.stats`); after a switch or a delete the list is
// read again, so the badges, balances and strip show what the server holds.

export type Side = 'debit' | 'credit';

/** A row of `GET /api/v1/partners?include=balance`: balances in the base currency as of today, a side null at zero. */
export type PartnerRow = {
  id: number;
  code: string;
  name: string;
  is_customer: boolean;
  is_supplier: boolean;
  tax_number: string | null;
  phone: string | null;
  email: string | null;
  currency: { id: number; code: string } | null;
  receivable_account: { id: number; code: string; name_ar: string } | null;
  payable_account: { id: number; code: string; name_ar: string } | null;
  credit_limit: Money | null;
  payment_terms_days: number | null;
  is_active: boolean;
  receivable_balance: Money | null;
  receivable_side: Side | null;
  payable_balance: Money | null;
  payable_side: Side | null;
  over_limit: boolean;
};

/** A figure of `meta.stats` (screens S3, 1.1): as of today, so `previous` and `change` are null. */
export type StatValue = { value: string | number; previous: string | number | null; change: string | null };

export type PartnerStats = Record<'active_count' | 'receivables_total' | 'payables_total' | 'over_limit_count', StatValue>;

export type PartnersMeta = { currency_code: string; stats?: PartnerStats };

export const partnersQueryKey = ['partners'] as const;

export type PartnerAction = 'deactivate' | 'activate' | 'delete';

/** `POST /api/v1/partners/{id}/deactivate` or `/activate`, or `DELETE` (409 `has_history` when something points at it, R-12). */
export function usePartnerAction() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ partner, action }: { partner: PartnerRow; action: PartnerAction }) =>
      action === 'delete' ? api.delete(`/api/v1/partners/${partner.id}`) : api.post(`/api/v1/partners/${partner.id}/${action}`),
    onSettled: () => queryClient.invalidateQueries({ queryKey: partnersQueryKey }),
  });
}

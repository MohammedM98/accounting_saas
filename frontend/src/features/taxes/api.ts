import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import type { TaxValues } from './schema';

// The calls of S3-03 part 5. The list is DataTable's (`GET /api/v1/taxes`, paged, sorted and filtered
// on the server); `in_use` and the two default flags are the API's (decision 139). Every write marks
// the taxes stale, so the list and the pickers of other screens show what the server holds.

export type AccountRef = { id: number; code: string; name_ar: string };

/** A row of `GET /api/v1/taxes`; `rate` is the four-place string the API gives ("16.0000"). */
export type Tax = {
  id: number;
  code: string;
  name: string;
  rate: string;
  sales_account: AccountRef | null;
  purchase_account: AccountRef | null;
  is_active: boolean;
  is_default_sales: boolean;
  is_default_purchase: boolean;
  in_use: boolean;
};

export const taxesQueryKey = ['taxes'] as const;

/** `POST /api/v1/taxes`, or `PUT /api/v1/taxes/{id}` with the whole form. */
export function useSaveTax(id: number | undefined) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (values: TaxValues) => (id === undefined ? api.post<{ data: Tax }>('/api/v1/taxes', values) : api.put<{ data: Tax }>(`/api/v1/taxes/${id}`, values)),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: taxesQueryKey }),
  });
}

export type TaxAction = 'deactivate' | 'activate' | 'delete';

/** The row menu's actions; `delete` answers `{"deleted": true}`, the others the tax. */
export function useTaxAction() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ tax, action }: { tax: Tax; action: TaxAction }) => (action === 'delete' ? api.delete(`/api/v1/taxes/${tax.id}`) : api.post(`/api/v1/taxes/${tax.id}/${action}`)),
    onSettled: () => queryClient.invalidateQueries({ queryKey: taxesQueryKey }),
  });
}

type SystemAccount = AccountRef & { system_key: string | null };

/**
 * The system account a new tax opens on (part 2's defaults: `vat_output` for sales, `vat_input` for
 * purchases), found among the final, active accounts of its type; none, the picker opens empty
 * (decision 153).
 */
export function useSystemAccount(type: 'liability' | 'asset', key: 'vat_output' | 'vat_input', enabled: boolean) {
  const query = new URLSearchParams({ 'filter[type]': type, 'filter[postable]': '1', per_page: '100' });
  return useQuery({
    queryKey: ['accounts', 'system', type, key],
    queryFn: () => api.get<{ data: SystemAccount[] }>(`/api/v1/accounts?${query}`),
    select: (answer): AccountRef | null => {
      const found = answer.data.find((account) => account.system_key === key);
      return found ? { id: found.id, code: found.code, name_ar: found.name_ar } : null;
    },
    enabled,
  });
}

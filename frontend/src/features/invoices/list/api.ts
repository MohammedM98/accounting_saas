import { useMutation, useQueryClient } from '@tanstack/react-query';
import type { Currency } from '@/components/shared/data-table/columns';
import type { StatValue } from '@/components/shared/layout/stats-strip';
import { api } from '@/lib/api';
import type { Money } from '@/lib/money';

// The calls of S3-05 part 5. The list itself is DataTable's (`GET /api/v1/invoices?filter[type]=…`, paged,
// sorted and filtered on the server, with `meta.stats`, decision 158); after a draft is deleted it is read again.

export type InvoiceStatus = 'draft' | 'approved' | 'partially_paid' | 'paid' | 'cancelled';

/** A row of `GET /api/v1/invoices`; a draft's number, base total and open balance are null (its rate is fixed at approval). */
export type InvoiceRow = {
  id: number;
  type: 'sales' | 'purchase' | 'sales_return' | 'purchase_return';
  number: string | null;
  status: InvoiceStatus;
  invoice_date: string;
  due_date: string | null;
  partner: { id: number; code: string; name: string };
  currency: Currency & { id: number };
  total: Money;
  paid_amount: Money;
  open_balance: Money | null;
  base_total: Money | null;
  is_overdue: boolean;
  branch: { id: number; name: string } | null;
};

/** The figures of a sales list: `overdue` and its count as of today, so with no comparison. */
export type SalesStats = Record<'count' | 'invoiced' | 'collected' | 'overdue' | 'overdue_count', StatValue>;

export type SalesMeta = { currency_code: string; stats?: SalesStats };

export const invoicesQueryKey = ['invoices'] as const;

/** `DELETE /api/v1/invoices/{id}`: a draft only (409 `document_not_draft` otherwise). */
export const deleteInvoice = (id: number) => api.delete(`/api/v1/invoices/${id}`);

export function useDeleteInvoice() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (invoice: InvoiceRow) => deleteInvoice(invoice.id),
    onSettled: () => queryClient.invalidateQueries({ queryKey: invoicesQueryKey }),
  });
}

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api, ApiError } from '@/lib/api';
import type { Money } from '@/lib/money';
import { deleteInvoice, invoicesQueryKey, type InvoiceRow, type InvoiceStatus } from '../list/api';
import { samePayload, toForm, toPayload, type InvoicePayload } from './schema';

// The calls of S3-06 part 5. Every write marks the invoices stale, so S3-05 reads again; an approval marks
// the balances it moves too.

/** A line of `GET /api/v1/invoices/{id}`; its amounts come with PK-07-P4-03. */
export type InvoiceItem = {
  line_no: number;
  description: string;
  account: { id: number; code: string; name_ar: string };
  cost_center: { id: number; code: string; name: string } | null;
  quantity: string;
  unit_price: Money;
  discount_amount: Money;
  tax: { id: number; code: string; name: string } | null;
};

/** `GET /api/v1/invoices/{id}`, and the answer of `POST`, `PUT` and `…/approve`: what the form reads of it. */
export type Invoice = {
  id: number;
  type: 'sales' | 'purchase' | 'sales_return' | 'purchase_return';
  number: string | null;
  status: InvoiceStatus;
  invoice_date: string;
  due_date: string | null;
  branch: { id: number; name: string } | null;
  partner: { id: number; code: string; name: string; tax_number: string | null; address: string | null };
  currency: { id: number; code: string; decimal_places: number };
  exchange_rate: string;
  prices_include_tax: boolean;
  notes: string | null;
  created_by: { id: number; name: string };
  approved_by: { id: number; name: string } | null;
  items: InvoiceItem[];
};

const invoiceKey = (id: number | string) => [...invoicesQueryKey, 'one', String(id)] as const;
const readInvoice = (id: number | string) => api.get<{ data: Invoice }>(`/api/v1/invoices/${id}`).then((answer) => answer.data);

/** One invoice; another company's id answers 404. */
export function useInvoice(id: string | undefined) {
  return useQuery({ queryKey: invoiceKey(id ?? ''), queryFn: () => readInvoice(id!), enabled: id !== undefined });
}

/** No answer came (a cut connection, a gateway's page): the server may have done what was asked. */
export const unanswered = (error: unknown) => error instanceof ApiError && (error.status === 0 || error.status >= 500);

/**
 * The draft a `POST` saved whose answer never came: one of this user's drafts for the same customer and
 * date that holds exactly what was sent; null when there is none, so the `POST` did not reach the server.
 */
export async function findSaved(sent: InvoicePayload[], userId: number): Promise<number | null> {
  for (const body of sent) {
    const query = new URLSearchParams({ 'filter[type]': 'sales', 'filter[status]': 'draft', 'filter[partner_id]': String(body.partner_id), 'filter[date_from]': body.invoice_date, 'filter[date_to]': body.invoice_date, per_page: '100' });
    const rows = (await api.get<{ data: InvoiceRow[] }>(`/api/v1/invoices?${query.toString()}`)).data;
    // The newest first: an older draft of the same content is the last to be taken.
    for (const { id } of rows.toSorted((a, b) => b.id - a.id)) {
      const invoice = await readInvoice(id);
      if (invoice.created_by.id === userId && samePayload(toPayload(toForm(invoice)), body)) return id;
    }
  }
  return null;
}

/** `POST /api/v1/invoices`, or `PUT …/{id}` on a draft; both answer the invoice. */
export function useSaveInvoice() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, body }: { id: number | undefined; body: InvoicePayload }) =>
      (id === undefined ? api.post<{ data: Invoice }>('/api/v1/invoices', { type: 'sales', ...body }) : api.put<{ data: Invoice }>(`/api/v1/invoices/${id}`, body)).then((answer) => answer.data),
    onSuccess: (saved) => {
      queryClient.setQueryData(invoiceKey(saved.id), saved);
      return queryClient.invalidateQueries({ queryKey: invoicesQueryKey });
    },
  });
}

/** `POST /api/v1/invoices/{id}/approve`: the form reads the approved invoice, which opens S3-09. */
export function useApproveInvoice() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (id: number) => api.post<{ data: Invoice }>(`/api/v1/invoices/${id}/approve`).then((answer) => answer.data),
    onSuccess: (approved) => queryClient.setQueryData(invoiceKey(approved.id), approved),
    // Not waited for: with no connection the reading would hold the refusal back.
    onSettled: () => void Promise.all([invoicesQueryKey, ['partners'], ['accounts'], ['journal-entries']].map((queryKey) => queryClient.invalidateQueries({ queryKey }))),
  });
}

/** `DELETE /api/v1/invoices/{id}`: a draft only. One already deleted is as good as deleted now. */
export function useDeleteDraft() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (id: number) =>
      deleteInvoice(id).catch((error: unknown) => {
        if (!(error instanceof ApiError && error.status === 404)) throw error;
      }),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: [...invoicesQueryKey], refetchType: 'none' }),
  });
}

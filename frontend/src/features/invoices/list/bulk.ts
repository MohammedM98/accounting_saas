import type { BulkAction } from '@/components/shared/data-table/data-table';
import { api, ApiError, refusal } from '@/lib/api';
import { deleteInvoice, type InvoiceRow } from './api';

// The bulk bar of the invoice lists (screens S3, section 1.1): one PDF and one file of the ticked rows,
// both built by the server, and "حذف المسودات", which asks for one draft after the other and
// reports each one refused with the server's message.

const idsQuery = (ids: number[], query = new URLSearchParams()) => {
  for (const id of ids) query.append('filter[ids][]', String(id));
  return query;
};

/** `failed`: the words for a refusal with no message of its own (offline). `manage`: invoices.create, and not a read-only company. */
export function invoiceBulkActions(type: InvoiceRow['type'], manage: boolean, failed: string): BulkAction<InvoiceRow>[] {
  return [
    { key: 'print', run: (ids) => api.print(`/api/v1/invoices/print?${idsQuery(ids)}`) },
    { key: 'export', run: (ids) => api.download(`/api/v1/invoices/export?${idsQuery(ids, new URLSearchParams({ format: 'xlsx', 'filter[type]': type }))}`) },
    ...(manage ? [{ key: 'deleteDrafts', enabled: (rows: InvoiceRow[]) => rows.every((row) => row.status === 'draft'), run: (ids: number[]) => deleteDrafts(ids, failed) } as const] : []),
  ];
}

async function deleteDrafts(ids: number[], failed: string) {
  const refused: { id: number; message: string }[] = [];
  for (const [n, id] of ids.entries()) {
    try {
      await deleteInvoice(id);
    } catch (error) {
      // Gone already (another user deleted it): what was asked for is done (decision 165).
      if (error instanceof ApiError && error.status === 404) continue;
      const message = refusal(error) ?? failed;
      // Too many requests: the ones after it would be refused too.
      if (error instanceof ApiError && error.status === 429) return { failed: [...refused, ...ids.slice(n).map((left) => ({ id: left, message }))] };
      refused.push({ id, message });
    }
  }
  return { failed: refused };
}

import { RiDeleteBinLine, RiPencilLine } from '@remixicon/react';
import type { Column } from '@/components/shared/data-table/data-table';
import type { JournalEntryRow } from './api';

// The columns of S2-05 part 2, in its order. A draft has no number and no base amount yet (R-06):
// "مسودة" and "—". The phone's card shows the number, date, description, amount and status badge.
// `menu`: the draft row's menu, or none for a user without `journal.create` or a read-only company.

/** The eleven values of `journal_entries.type` (database section 4), in the order of S2-05's filter. */
export const ENTRY_TYPES = ['manual', 'opening', 'sales_invoice', 'purchase_invoice', 'sales_return', 'purchase_return', 'receipt', 'payment', 'cheque', 'closing', 'reversal'] as const;

export function entryColumns(menu: { edit: (entry: JournalEntryRow) => void; remove: (entry: JournalEntryRow) => void } | null): Column<JournalEntryRow>[] {
  const columns: Column<JournalEntryRow>[] = [
    { key: 'number', header: 'journal.list.number', type: 'code', sortable: true, fallback: 'status.entry.draft' },
    { key: 'entry_date', header: 'journal.list.date', type: 'date', sortable: true },
    { key: 'description', header: 'journal.list.description', type: 'text' },
    { key: 'reference', header: 'journal.list.reference', type: 'code' },
    { key: 'type', header: 'journal.list.type', type: 'text', named: 'journal.types' },
    { key: 'status', header: 'journal.list.status', type: 'status', status: 'entry' },
    { key: 'total_debit', header: 'journal.list.amount', type: 'money', currency: 'base', sortable: true },
    { key: 'lines_count', header: 'journal.list.lines', type: 'text' },
    { key: 'branch.name', header: 'journal.list.branch', type: 'text' },
    { key: 'created_by.name', header: 'journal.list.createdBy', type: 'text' },
    { key: 'posted_at', header: 'journal.list.postedAt', type: 'moment', sortable: true },
  ];
  if (!menu) return columns;
  return [
    ...columns,
    {
      key: 'actions',
      header: 'journal.list.actions',
      type: 'actions',
      actions: (entry) =>
        entry.status === 'draft'
          ? [
              { key: 'edit', label: 'journal.list.edit', icon: RiPencilLine, onSelect: menu.edit },
              { key: 'delete', label: 'journal.list.delete', icon: RiDeleteBinLine, tone: 'error', onSelect: menu.remove },
            ]
          : [],
    },
  ];
}

import { RiArrowGoBackLine, RiDeleteBinLine, RiPencilLine, RiPrinterLine } from '@remixicon/react';
import type { Column } from '@/components/shared/data-table/data-table';
import type { InvoiceRow } from './api';

// The columns of S3-05 part 2, in its order: the state beside the customer and the money after it, so both
// are in view at 1280; "الاستحقاق" folds away below 1440 px, the base total, the currency and the branch
// below 1800 px (decision 165). A draft has no number, open balance or base total yet: "مسودة" and "—".
// The phone's card: number, customer, date, total and the state.

/** The row menu's entries: `print` for everyone, the others for invoices.create in a company that may write. */
type Menu = { print: (invoice: InvoiceRow) => void; edit?: (invoice: InvoiceRow) => void; remove?: (invoice: InvoiceRow) => void; giveBack?: (invoice: InvoiceRow) => void };

/** Exactly when S3-09's `can.return` is true: a wholly returned invoice is `cancelled` (decision 165). */
const RETURNABLE: InvoiceRow['status'][] = ['approved', 'partially_paid', 'paid'];

const own = (invoice: InvoiceRow) => invoice.currency;

export function salesColumns({ print, edit, remove, giveBack }: Menu): Column<InvoiceRow>[] {
  return [
    { key: 'number', header: 'invoices.list.number', type: 'code', sortable: true, fallback: 'status.invoice.draft' },
    { key: 'invoice_date', header: 'invoices.list.date', type: 'date', sortable: true },
    { key: 'partner.name', header: 'invoices.list.customer', type: 'text', sortable: true, sortKey: 'partner_name', truncate: true },
    { key: 'status', header: 'invoices.list.status', type: 'status', status: 'invoice', overdue: 'is_overdue', stacked: true },
    { key: 'due_date', header: 'invoices.list.dueDate', type: 'date', sortable: true, from: 1440 },
    { key: 'total', header: 'invoices.list.total', type: 'money', currency: own, sortable: true },
    { key: 'paid_amount', header: 'invoices.list.paid', type: 'money', currency: own },
    { key: 'open_balance', header: 'invoices.list.open', type: 'money', currency: own, sortable: true },
    { key: 'base_total', header: 'invoices.list.baseTotal', type: 'money', sortable: true, from: 1800 },
    { key: 'currency.code', header: 'invoices.list.currency', type: 'code', from: 1800 },
    { key: 'branch.name', header: 'invoices.list.branch', type: 'text', from: 1800 },
    {
      key: 'actions',
      header: 'invoices.list.actions',
      type: 'actions',
      // "تسجيل سند قبض" joins with PK-08 (S3-13).
      actions: (invoice) =>
        invoice.status === 'draft'
          ? [
              ...(edit ? [{ key: 'edit', label: 'invoices.list.edit', icon: RiPencilLine, onSelect: edit }] : []),
              ...(remove ? [{ key: 'delete', label: 'invoices.list.delete', icon: RiDeleteBinLine, tone: 'error' as const, onSelect: remove }] : []),
            ]
          : [
              { key: 'print', label: 'invoices.list.print', icon: RiPrinterLine, onSelect: print },
              ...(giveBack && RETURNABLE.includes(invoice.status) ? [{ key: 'return', label: 'invoices.list.return', icon: RiArrowGoBackLine, mirror: true, onSelect: giveBack }] : []),
            ],
    },
  ];
}

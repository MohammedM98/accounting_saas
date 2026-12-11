import type { Column } from '@/components/shared/data-table/data-table';
import type { LedgerLine } from './api';

// The columns of S2-09 part 2, in the server's fixed order (date, then number): nothing sorts here,
// because the running balance depends on the order. Every amount and balance is the API's. On a phone
// each line is a card: the date, number and description, the balance with its side, and the line's
// debit or credit.

export const ledgerColumns = (openEntry: boolean): Column<LedgerLine>[] => [
  { key: 'entry_date', header: 'reports.ledger.col.date', type: 'date' },
  { key: 'number', header: 'reports.ledger.col.number', type: 'code', href: openEntry ? (line) => `/journal-entries/${line.journal_entry_id}` : undefined },
  { key: 'description', header: 'reports.ledger.col.description', type: 'text', width: 'fill' },
  { key: 'partner.name', header: 'reports.ledger.col.partner', type: 'text' },
  { key: 'cost_center.name', header: 'reports.ledger.col.costCenter', type: 'text' },
  { key: 'base_debit', header: 'reports.ledger.col.debit', type: 'money', blankZero: true, card: 'labelled' },
  { key: 'base_credit', header: 'reports.ledger.col.credit', type: 'money', blankZero: true, card: 'labelled' },
  { key: 'balance', header: 'reports.ledger.col.balance', type: 'money', card: 'amount' },
  { key: 'balance_side', header: 'reports.ledger.col.side', type: 'text', named: 'reports.sides', blankZero: true, card: 'beside' },
];

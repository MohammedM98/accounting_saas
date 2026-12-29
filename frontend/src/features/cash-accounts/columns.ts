import { RiBook2Line, RiCheckboxCircleLine, RiDeleteBinLine, RiEditLine, RiForbidLine } from '@remixicon/react';
import type { Column, RowAction } from '@/components/shared/data-table/data-table';
import type { CashAccount } from './api';

// The columns of S3-04 part 2. The name comes first, since DataTable names the row's menu by its first
// column, and the currency before the branch, so the phone's card shows part 1's four: the name, the type,
// the currency and the balance. The ledger's code sits under its name and the account number under its bank,
// so the balance and the row menu fit the page at 1280 (decision 155). The balance is the API's, in the row's own currency with its
// code. `menu`: the row menu, or none in a read-only company; a used one is never deleted (`in_use`).

export type CashAccountMenu = {
  edit: (box: CashAccount) => void;
  /** For `reports.view` only. */
  ledger?: (box: CashAccount) => void;
  off: (box: CashAccount) => void;
  on: (box: CashAccount) => void;
  remove: (box: CashAccount) => void;
};

export function cashAccountColumns(menu: CashAccountMenu | null): Column<CashAccount>[] {
  const columns: Column<CashAccount>[] = [
    { key: 'name', header: 'cashAccounts.list.name', type: 'text', sortable: true },
    { key: 'type', header: 'cashAccounts.list.type', type: 'status', status: 'cash_account', sortable: true },
    { key: 'currency.code', header: 'cashAccounts.list.currency', type: 'code' },
    { key: 'branch.name', header: 'cashAccounts.list.branch', type: 'text' },
    { key: 'account.name_ar', header: 'cashAccounts.list.account', type: 'text', under: 'account.code' },
    { key: 'bank_name', header: 'cashAccounts.list.bank', type: 'text', under: 'account_number' },
    { key: 'balance', header: 'cashAccounts.list.balance', type: 'money', sortable: true, currency: (box) => box.currency },
    { key: 'is_active', header: 'cashAccounts.list.status', type: 'status', status: 'record' },
  ];
  if (!menu) return columns;
  return [
    ...columns,
    {
      key: 'actions',
      header: 'cashAccounts.list.actions',
      type: 'actions',
      actions: (box) => {
        const items: (RowAction<CashAccount> | false | undefined)[] = [
          { key: 'edit', label: 'cashAccounts.list.edit', icon: RiEditLine, onSelect: menu.edit },
          menu.ledger && { key: 'ledger', label: 'cashAccounts.list.ledger', icon: RiBook2Line, onSelect: menu.ledger },
          box.is_active
            ? { key: 'off', label: 'cashAccounts.list.deactivate', icon: RiForbidLine, onSelect: menu.off }
            : { key: 'on', label: 'cashAccounts.list.activate', icon: RiCheckboxCircleLine, onSelect: menu.on },
          !box.in_use && { key: 'delete', label: 'cashAccounts.list.delete', icon: RiDeleteBinLine, tone: 'error', onSelect: menu.remove },
        ];
        return items.filter((item): item is RowAction<CashAccount> => Boolean(item));
      },
    },
  ];
}

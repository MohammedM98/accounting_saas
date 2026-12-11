import { RiBook2Line, RiCheckboxCircleLine, RiDeleteBinLine, RiEditLine, RiForbidLine, RiNodeTree } from '@remixicon/react';
import type { Column, RowAction } from '@/components/shared/data-table/data-table';
import type { Account } from './api';

// The columns of S2-01 part 2, in its order: the balance and its side as the API gives them (a zero
// balance has no side), beside the code and name on a phone's card.
// A system account says so beside its name ("حساب نظام"), and its column names the key in Arabic.
// A search adds each match's path after its name. `menu` holds the actions the user may take: a
// system account is never switched off or deleted, and only a group takes a child.

export type AccountMenu = {
  addChild?: (account: Account) => void;
  edit?: (account: Account) => void;
  ledger?: (account: Account) => void;
  off?: (account: Account) => void;
  on?: (account: Account) => void;
  remove?: (account: Account) => void;
};

export function accountColumns(menu: AccountMenu, searching: boolean): Column<Account>[] {
  const columns: Column<Account>[] = [
    { key: 'code', header: 'accounts.tree.code', type: 'code', sortable: true, width: 'sm' },
    { key: 'name_ar', header: 'accounts.tree.name', type: 'text', sortable: true, tag: (account) => (account.system_key ? 'accounts.tree.system' : null) },
    ...(searching ? [{ key: 'path', header: 'accounts.tree.path', type: 'text' } as const] : []),
    { key: 'type', header: 'accounts.tree.type', type: 'text', named: 'accounts.types' },
    { key: 'is_group', header: 'accounts.tree.kind', type: 'status', status: 'account_kind' },
    { key: 'currency.code', header: 'accounts.tree.currency', type: 'code', fallback: 'accounts.tree.anyCurrency' },
    { key: 'system_key', header: 'accounts.tree.systemKey', type: 'text', named: 'accounts.systemKeys' },
    { key: 'balance', header: 'accounts.tree.balance', type: 'money', card: 'amount' },
    { key: 'balance_side', header: 'accounts.tree.side', type: 'text', named: 'reports.sides', blankZero: true, card: 'beside' },
    { key: 'is_active', header: 'accounts.tree.status', type: 'status', status: 'record' },
  ];
  const actions = (account: Account) => {
    const items: (RowAction<Account> | false | undefined)[] = [
      account.is_group && menu.addChild && { key: 'child', label: 'accounts.tree.addChild', icon: RiNodeTree, onSelect: menu.addChild },
      menu.edit && { key: 'edit', label: 'accounts.tree.edit', icon: RiEditLine, onSelect: menu.edit },
      menu.ledger && { key: 'ledger', label: 'accounts.tree.ledger', icon: RiBook2Line, onSelect: menu.ledger },
      account.is_active
        ? !account.system_key && menu.off && { key: 'off', label: 'accounts.tree.deactivate', icon: RiForbidLine, onSelect: menu.off }
        : menu.on && { key: 'on', label: 'accounts.tree.activate', icon: RiCheckboxCircleLine, onSelect: menu.on },
      !account.system_key && menu.remove && { key: 'delete', label: 'accounts.tree.delete', icon: RiDeleteBinLine, tone: 'error', onSelect: menu.remove },
    ];
    return items.filter((item): item is RowAction<Account> => Boolean(item));
  };
  return [...columns, { key: 'actions', header: 'accounts.tree.actions', type: 'actions', actions }];
}

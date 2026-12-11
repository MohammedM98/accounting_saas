import { RiDeleteBinLine, RiPencilLine, RiUserFollowLine, RiUserForbidLine } from '@remixicon/react';
import type { Column, RowAction } from '@/components/shared/data-table/data-table';
import type { PartnerRow } from './api';

// The columns of S3-01 part 2, in its order. With `kind=customer` the supplier's balance and side are
// left out, with `kind=supplier` the customer's balance, side, credit limit and its badge (decision 147).
// The phone's card: the code, the name and the kinds, the phone with its label, and the kind's balance
// with its side; on the list of both kinds the supplier's balance and side follow with their labels.
// `menu`: the row menu for partners.manage, none otherwise or in a read-only company. "كشف حساب" and the
// invoice and voucher links join with PK-07 and PK-08 (S3-01 part 3, S3-18).

export type Kind = 'customer' | 'supplier' | null;

type Menu = { edit: (partner: PartnerRow) => void; off: (partner: PartnerRow) => void; on: (partner: PartnerRow) => void; remove: (partner: PartnerRow) => void };

export function partnerColumns(kind: Kind, menu: Menu | null): Column<PartnerRow>[] {
  const customers = kind !== 'supplier';
  const suppliers = kind !== 'customer';
  const columns: Column<PartnerRow>[] = [
    { key: 'code', header: 'partners.list.code', type: 'code', sortable: true },
    { key: 'name', header: 'partners.list.name', type: 'text', sortable: true },
    {
      key: 'kind',
      header: 'partners.list.kind',
      type: 'status',
      status: 'partner_kind',
      states: (partner) => [...(partner.is_customer ? ['customer'] : []), ...(partner.is_supplier ? ['supplier'] : [])],
    },
    { key: 'phone', header: 'partners.list.phone', type: 'code', card: 'labelled' },
    { key: 'tax_number', header: 'partners.list.taxNumber', type: 'code' },
    { key: 'currency.code', header: 'partners.list.proposedCurrency', type: 'code', fallback: 'partners.list.baseCurrency' },
    ...(customers
      ? ([
          { key: 'receivable_balance', header: 'partners.list.receivable', type: 'money', sortable: true, card: 'amount' },
          { key: 'receivable_side', header: 'partners.list.receivableSide', type: 'text', named: 'partners.list.side', blankZero: true, card: 'beside' },
        ] as Column<PartnerRow>[])
      : []),
    ...(suppliers
      ? ([
          { key: 'payable_balance', header: 'partners.list.payable', type: 'money', sortable: true, card: customers ? 'labelled' : 'amount' },
          { key: 'payable_side', header: 'partners.list.payableSide', type: 'text', named: 'partners.list.side', blankZero: true, card: customers ? 'labelled' : 'beside' },
        ] as Column<PartnerRow>[])
      : []),
    ...(customers
      ? ([
          { key: 'credit_limit', header: 'partners.list.creditLimit', type: 'money', fallback: 'partners.list.noLimit' },
          { key: 'over_limit', header: 'partners.list.overLimit', type: 'status', status: 'credit' },
        ] as Column<PartnerRow>[])
      : []),
    { key: 'is_active', header: 'partners.list.status', type: 'status', status: 'record' },
  ];
  if (!menu) return columns;
  return [
    ...columns,
    {
      key: 'actions',
      header: 'partners.list.actions',
      type: 'actions',
      actions: (partner) => {
        const items: RowAction<PartnerRow>[] = [{ key: 'edit', label: 'partners.list.edit', icon: RiPencilLine, onSelect: menu.edit }];
        items.push(
          partner.is_active
            ? { key: 'off', label: 'partners.list.deactivate', icon: RiUserForbidLine, onSelect: menu.off }
            : { key: 'on', label: 'partners.list.activate', icon: RiUserFollowLine, onSelect: menu.on },
        );
        items.push({ key: 'delete', label: 'partners.list.delete', icon: RiDeleteBinLine, tone: 'error', onSelect: menu.remove });
        return items;
      },
    },
  ];
}

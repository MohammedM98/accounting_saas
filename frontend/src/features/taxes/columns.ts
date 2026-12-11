import { RiCheckboxCircleLine, RiDeleteBinLine, RiEditLine, RiForbidLine } from '@remixicon/react';
import type { Column, RowAction } from '@/components/shared/data-table/data-table';
import type { Tax } from './api';

// The columns of S3-03 part 2, in its order; the rate as the API gives it, with its sign. The default
// badges are the API's flags and, for settings.manage, open the defaults tab of S1-12 (`defaultsHref`).
// The phone's card shows the code, the name and the rate, then the status. `menu`: the row menu, or
// none in a read-only company. A default tax is never switched off or deleted (decision 103), a used
// one never deleted (`in_use`).

export type TaxMenu = { edit: (tax: Tax) => void; off: (tax: Tax) => void; on: (tax: Tax) => void; remove: (tax: Tax) => void };

const isDefault = (tax: Tax) => tax.is_default_sales || tax.is_default_purchase;

export function taxColumns(menu: TaxMenu | null, defaultsHref: string | undefined): Column<Tax>[] {
  const columns: Column<Tax>[] = [
    { key: 'code', header: 'taxes.list.code', type: 'code', sortable: true, width: 'sm' },
    { key: 'name', header: 'taxes.list.name', type: 'text', sortable: true },
    { key: 'rate', header: 'taxes.list.rate', type: 'code', sortable: true, suffix: '%' },
    { key: 'sales_account.name_ar', header: 'taxes.list.sales_account', type: 'text' },
    { key: 'purchase_account.name_ar', header: 'taxes.list.purchase_account', type: 'text' },
    { key: 'is_active', header: 'taxes.list.status', type: 'status', status: 'record' },
    {
      key: 'defaults',
      header: 'taxes.list.defaults',
      type: 'status',
      status: 'tax_default',
      stacked: true,
      states: (tax) => [tax.is_default_sales && 'default_sales', tax.is_default_purchase && 'default_purchase'].filter((state): state is string => state !== false),
      href: () => defaultsHref,
    },
  ];
  if (!menu) return columns;
  return [
    ...columns,
    {
      key: 'actions',
      header: 'taxes.list.actions',
      type: 'actions',
      actions: (tax) => {
        const items: (RowAction<Tax> | false)[] = [
          { key: 'edit', label: 'taxes.list.edit', icon: RiEditLine, onSelect: menu.edit },
          !isDefault(tax) && (tax.is_active ? { key: 'off', label: 'taxes.list.deactivate', icon: RiForbidLine, onSelect: menu.off } : { key: 'on', label: 'taxes.list.activate', icon: RiCheckboxCircleLine, onSelect: menu.on }),
          !isDefault(tax) && !tax.in_use && { key: 'delete', label: 'taxes.list.delete', icon: RiDeleteBinLine, tone: 'error', onSelect: menu.remove },
        ];
        return items.filter((item): item is RowAction<Tax> => item !== false);
      },
    },
  ];
}

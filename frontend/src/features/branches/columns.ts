import { RiCheckboxCircleLine, RiDeleteBinLine, RiEditLine, RiForbidLine, RiStarLine } from '@remixicon/react';
import type { Column, RowAction } from '@/components/shared/data-table/data-table';
import type { Branch } from './api';

// The columns of S1-11 part 2, in its order; "الافتراضي" is the badge beside the default branch's
// name. The phone's card shows the code, the name with its badge and the address, then the status.
// `menu`: the row menu, or none in a read-only company. The default branch is never switched off or
// deleted (decision 64), and is already the default.

export type BranchMenu = { edit: (branch: Branch) => void; makeDefault: (branch: Branch) => void; off: (branch: Branch) => void; on: (branch: Branch) => void; remove: (branch: Branch) => void };

export function branchColumns(menu: BranchMenu | null): Column<Branch>[] {
  const columns: Column<Branch>[] = [
    { key: 'code', header: 'branches.list.code', type: 'code', sortable: true, width: 'sm' },
    { key: 'name', header: 'branches.list.name', type: 'text', sortable: true, tag: (branch) => (branch.is_default ? 'branches.list.default' : null) },
    { key: 'address', header: 'branches.list.address', type: 'text', width: 'fill' },
    { key: 'phone', header: 'branches.list.phone', type: 'code' },
    { key: 'is_active', header: 'branches.list.status', type: 'status', status: 'record' },
  ];
  if (!menu) return columns;
  return [
    ...columns,
    {
      key: 'actions',
      header: 'branches.list.actions',
      type: 'actions',
      actions: (branch) => {
        const items: (RowAction<Branch> | false)[] = [
          { key: 'edit', label: 'branches.list.edit', icon: RiEditLine, onSelect: menu.edit },
          !branch.is_default && branch.is_active && { key: 'default', label: 'branches.list.makeDefault', icon: RiStarLine, onSelect: menu.makeDefault },
          !branch.is_default && (branch.is_active ? { key: 'off', label: 'branches.list.deactivate', icon: RiForbidLine, onSelect: menu.off } : { key: 'on', label: 'branches.list.activate', icon: RiCheckboxCircleLine, onSelect: menu.on }),
          !branch.is_default && { key: 'delete', label: 'branches.list.delete', icon: RiDeleteBinLine, tone: 'error', onSelect: menu.remove },
        ];
        return items.filter((item): item is RowAction<Branch> => item !== false);
      },
    },
  ];
}

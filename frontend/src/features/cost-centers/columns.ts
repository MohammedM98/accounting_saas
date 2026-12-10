import { RiCheckboxCircleLine, RiDeleteBinLine, RiEditLine, RiForbidLine, RiNodeTree } from '@remixicon/react';
import type { Column, RowAction } from '@/components/shared/data-table/data-table';
import type { CostCenter } from './api';

// The columns of S2-08 part 2, in its order. A search adds each match's path after its name. `menu`
// is the row menu, or none in a read-only company; only a group takes a sub-center.

export type CostCenterMenu = {
  addChild: (center: CostCenter) => void;
  edit: (center: CostCenter) => void;
  off: (center: CostCenter) => void;
  on: (center: CostCenter) => void;
  remove: (center: CostCenter) => void;
};

export function costCenterColumns(menu: CostCenterMenu | null, searching: boolean): Column<CostCenter>[] {
  const columns: Column<CostCenter>[] = [
    { key: 'code', header: 'costCenters.list.code', type: 'code', sortable: true, width: 'sm' },
    { key: 'name', header: 'costCenters.list.name', type: 'text', sortable: true },
    ...(searching ? [{ key: 'path', header: 'costCenters.list.path', type: 'text' } as const] : []),
    { key: 'is_group', header: 'costCenters.list.kind', type: 'status', status: 'center_kind' },
    { key: 'is_active', header: 'costCenters.list.status', type: 'status', status: 'record' },
    { key: 'children_count', header: 'costCenters.list.children', type: 'code', width: 'xs' },
  ];
  if (!menu) return columns;
  const actions = (center: CostCenter) => {
    const items: (RowAction<CostCenter> | false)[] = [
      center.is_group && { key: 'child', label: 'costCenters.list.addChild', icon: RiNodeTree, onSelect: menu.addChild },
      { key: 'edit', label: 'costCenters.list.edit', icon: RiEditLine, onSelect: menu.edit },
      center.is_active
        ? { key: 'off', label: 'costCenters.list.deactivate', icon: RiForbidLine, onSelect: menu.off }
        : { key: 'on', label: 'costCenters.list.activate', icon: RiCheckboxCircleLine, onSelect: menu.on },
      { key: 'delete', label: 'costCenters.list.delete', icon: RiDeleteBinLine, tone: 'error', onSelect: menu.remove },
    ];
    return items.filter((item): item is RowAction<CostCenter> => item !== false);
  };
  return [...columns, { key: 'actions', header: 'costCenters.list.actions', type: 'actions', actions }];
}

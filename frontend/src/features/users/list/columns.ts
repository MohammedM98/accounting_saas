import { RiUserForbidLine, RiUserFollowLine } from '@remixicon/react';
import type { Column } from '@/components/shared/data-table/data-table';
import type { User } from './api';

// The columns of S1-08 part 2, in its order. The phone's card shows the name (with "المالك"), the
// email, the role and the status badge. `menu`: the row menu, or none in a read-only company.

export function userColumns(menu: { off: (user: User) => void; on: (user: User) => void; busy: boolean } | null): Column<User>[] {
  const columns: Column<User>[] = [
    { key: 'name', header: 'users.list.name', type: 'text', sortable: true, tag: (user) => (user.is_owner ? 'users.list.owner' : null) },
    { key: 'email', header: 'users.list.email', type: 'code', sortable: true },
    { key: 'role.name_ar', header: 'users.list.role', type: 'text' },
    { key: 'branch.name', header: 'users.list.branch', type: 'text' },
    { key: 'is_active', header: 'users.list.status', type: 'status', status: 'user' },
    { key: 'two_factor_enabled', header: 'users.list.twoFactor', type: 'status', status: 'two_factor' },
    { key: 'last_login_at', header: 'users.list.lastLogin', type: 'moment', sortable: true },
  ];
  if (!menu) return columns;
  return [
    ...columns,
    {
      key: 'actions',
      header: 'users.list.actions',
      type: 'actions',
      // The registering owner is never switched off (V-32); nothing to choose while a switch runs.
      actions: (user) =>
        menu.busy
          ? []
          : user.is_active
            ? user.is_owner
              ? []
              : [{ key: 'off', label: 'users.list.deactivate', icon: RiUserForbidLine, tone: 'error', onSelect: menu.off }]
            : [{ key: 'on', label: 'users.list.activate', icon: RiUserFollowLine, onSelect: menu.on }],
    },
  ];
}

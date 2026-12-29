import type { Column } from '@/components/shared/data-table/data-table';
import type { Ability } from '@/lib/permissions';
import type { AuditRow } from './api';

// The columns of S1-13 part 2, in its order; the before, after and browser are in the row's view
// (ChangeView). The phone's card shows the first three: when, who, what.

/** Each record's screen and the ability that opens it (decision 77); a table not listed has no link. */
const RECORD_SCREENS: Record<string, { ability: Ability; to: (id: number) => string }> = {
  users: { ability: 'users.manage', to: (id) => `/users/${id}/edit` },
  branches: { ability: 'branches.manage', to: () => '/branches' },
  tenants: { ability: 'settings.manage', to: () => '/settings' },
  tenant_settings: { ability: 'settings.manage', to: () => '/settings' },
  document_sequences: { ability: 'settings.manage', to: () => '/settings/numbering' },
  roles: { ability: 'roles.view', to: () => '/roles' },
  permissions: { ability: 'roles.view', to: () => '/roles' },
  accounts: { ability: 'accounts.manage', to: (id) => `/accounts/${id}/edit` },
  currencies: { ability: 'currencies.manage', to: () => '/currencies' },
  // S2-03 (decision 81): the rate's currency is in the row's values, the screen lists every currency.
  exchange_rates: { ability: 'currencies.manage', to: () => '/currencies' },
  // S2-04 (decision 81): a year opens with its periods; a period's year is in no column of the row.
  fiscal_years: { ability: 'periods.manage', to: (id) => `/fiscal-years/${id}` },
  periods: { ability: 'periods.manage', to: () => '/fiscal-years' },
  cost_centers: { ability: 'cost-centers.manage', to: () => '/cost-centers' },
  journal_entries: { ability: 'journal.view', to: (id) => `/journal-entries/${id}` },
  partners: { ability: 'partners.manage', to: (id) => `/partners/${id}/edit` },
  // S3-03: the tax's dialog is opened from its list.
  taxes: { ability: 'taxes.manage', to: () => '/taxes' },
  // S3-04: the cash account's dialog is opened from its list.
  cash_accounts: { ability: 'cash-accounts.manage', to: () => '/cash-accounts' },
};

/** The label's link: the record's screen for a user who holds its ability; none on a deletion or a row with no record. */
export function recordHref(row: AuditRow, holds: (ability: Ability) => boolean): string | undefined {
  const screen = row.auditable_type === null ? undefined : RECORD_SCREENS[row.auditable_type];
  if (!screen || row.auditable_id === null || row.label === null || row.event === 'deleted' || !holds(screen.ability)) return undefined;
  return screen.to(row.auditable_id);
}

export function auditColumns(holds: (ability: Ability) => boolean): Column<AuditRow>[] {
  return [
    { key: 'created_at', header: 'auditLog.time', type: 'moment', sortable: true, width: 'md' },
    { key: 'user.name', header: 'auditLog.user', type: 'text', fallback: 'auditLog.system' },
    { key: 'event', header: 'auditLog.event', type: 'status', status: 'audit_event' },
    { key: 'auditable_type', header: 'auditLog.type', type: 'text', named: 'auditLog.types' },
    { key: 'label', header: 'auditLog.record', type: 'text', width: 'fill', href: (row) => recordHref(row, holds) },
    { key: 'ip_address', header: 'auditLog.ip', type: 'code' },
  ];
}

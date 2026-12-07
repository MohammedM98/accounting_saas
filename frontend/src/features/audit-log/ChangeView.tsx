import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import type { RowViewLine, RowViewSpec } from '@/components/shared/data-table/data-table';
import { formatMoment } from '@/lib/date';
import { holds, useMe } from '@/lib/permissions';
import type { AuditRow } from './api';
import { recordHref } from './columns';

// The row's view of S1-13: before and after side by side, field by field, then the record, the
// browser and the IP. Every value is text in its own <bdi>, never markup (SB-10). A security event's `action` shows
// by its Arabic name. The server never answers a secret (R-11, SB-08); a field named like one is
// still left out here, so a slip on the server never reaches the screen.

const SECRET = /password|secret|token|recovery/i;
// The row's own keys say nothing to the reader: the record is named under the table.
const HIDDEN = new Set(['id', 'tenant_id']);

export function useChangeView(): RowViewSpec<AuditRow> {
  const { t } = useTranslation();
  const me = useMe();

  const value = (field: string, value: unknown): ReactNode => {
    if (value === null || value === undefined || value === '') return null;
    if (field === 'action' && typeof value === 'string') return t(`auditLog.actions.${value}`, { defaultValue: value });
    if (typeof value === 'boolean') return t(value ? 'auditLog.view.yes' : 'auditLog.view.no');
    if (typeof value === 'object') return <bdi dir='ltr'>{JSON.stringify(value)}</bdi>;
    return <bdi>{String(value)}</bdi>;
  };

  const lines = (row: AuditRow): RowViewLine[] => {
    const before = row.old_values ?? {};
    const after = row.new_values ?? {};
    const fields = [...new Set([...Object.keys(before), ...Object.keys(after)])].filter((field) => !SECRET.test(field) && !HIDDEN.has(field));
    return fields.map((field) => ({
      key: field,
      label: t(`auditLog.fields.${field}`, { defaultValue: '' }) || <bdi dir='ltr'>{field}</bdi>,
      values: [value(field, before[field]), value(field, after[field])],
    }));
  };

  return {
    title: (row) => t('auditLog.view.title', { event: t(`status.audit_event.${row.event}`, { defaultValue: row.event }), time: formatMoment(row.created_at) }),
    label: 'auditLog.view.label',
    columns: ['auditLog.view.field', 'auditLog.view.before', 'auditLog.view.after'],
    lines,
    // The record too, with its link: a phone's card shows no record column (S1-13 part 3).
    facts: (row) => [
      { label: 'auditLog.type', value: row.auditable_type && t(`auditLog.types.${row.auditable_type}`, { defaultValue: row.auditable_type }) },
      { label: 'auditLog.record', value: row.label, href: recordHref(row, (ability) => holds(me.data, ability)) },
      { label: 'auditLog.view.browser', value: row.user_agent, ltr: true },
      { label: 'auditLog.ip', value: row.ip_address, ltr: true },
    ],
    empty: 'auditLog.view.none',
  };
}

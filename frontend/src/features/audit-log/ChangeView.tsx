import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import type { RowViewLine, RowViewSpec } from '@/components/shared/data-table/data-table';
import { formatMoment } from '@/lib/date';
import type { AuditRow } from './api';

// The row's view of S1-13: before and after side by side, field by field, then the browser and the
// IP. Every value is text in its own <bdi>, never markup (SB-10). A security event's `action` shows
// by its Arabic name. The server never answers a secret (R-11, SB-08); a field named like one is
// still left out here, so a slip on the server never reaches the screen.

const SECRET = /password|secret|token|recovery/i;

export function useChangeView(): RowViewSpec<AuditRow> {
  const { t } = useTranslation();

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
    const fields = [...new Set([...Object.keys(before), ...Object.keys(after)])].filter((field) => !SECRET.test(field));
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
    facts: (row) => [
      { label: 'auditLog.view.browser', value: row.user_agent, ltr: true },
      { label: 'auditLog.ip', value: row.ip_address, ltr: true },
    ],
    empty: 'auditLog.view.none',
  };
}

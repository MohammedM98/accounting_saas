import { RiCloseLine } from '@remixicon/react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { DataTable } from '@/components/shared/data-table/data-table';
import { FilterBar, type FilterField } from '@/components/shared/filter-bar';
import { ListPage } from '@/components/shared/layout/list-page';
import { PageHeader } from '@/components/shared/page-header';
import * as Button from '@/components/ui/button';
import * as CompactButton from '@/components/ui/compact-button';
import * as Tag from '@/components/ui/tag';
import { lastDays } from '@/lib/date';
import { holds, useMe } from '@/lib/permissions';
import { FailureAlert } from '@/features/auth/failure';
import { auditLogsQueryKey, EVENTS, useAuditUsers, type AuditRow } from './api';
import { useChangeView } from './ChangeView';
import { auditColumns } from './columns';

// S1-13 Audit log (docs/screens/S1.md), read-only, on the list pattern of S1-08: PageHeader with its
// line, FilterBar (the required date range, user, event, record type) and DataTable, newest first.
// A row opens in place to its before and after (a sheet on a phone). The range opens on the last 7
// days; opened from a document's "السجل" link (`auditable_type`, `auditable_id`, `label`), on the last
// 92 and filtered to that record, named in a chip that removes the filter (decision 77). A range the
// server refuses says so beside the dates.

const FROM = 'filter[date_from]';
const TO = 'filter[date_to]';
const RECORD_PARAMS = ['auditable_type', 'auditable_id', 'label'];

export function AuditLogPage() {
  const { t } = useTranslation();
  const me = useMe();
  const users = useAuditUsers();
  const view = useChangeView();
  const [address, setAddress] = useSearchParams();
  const [refusal, setRefusal] = useState<Record<string, string[]> | null>(null);

  const timeZone = me.data?.company?.timezone ?? 'Asia/Hebron';
  const type = address.get('auditable_type');
  const id = address.get('auditable_id');
  const record = type && id ? { type, id, label: address.get('label') } : null;
  const from = address.get(FROM);
  const to = address.get(TO);

  const setRange = (days: number) =>
    setAddress(
      (current) => {
        const next = new URLSearchParams(current);
        const range = lastDays(days, timeZone);
        next.set(FROM, range.from);
        next.set(TO, range.to);
        return next;
      },
      { replace: true },
    );
  // Both dates are required (decision 73): a page opened, or cleared, without either gets the default:
  // the last 92 days on its first opening from a document's link, else the last 7 (decision 77). One
  // date half-typed is the person's, sent as it is: the server's refusal shows beside the dates.
  const missing = !from && !to;
  const opened = useRef(false);
  useEffect(() => {
    if (missing) setRange(!opened.current && record ? 92 : 7);
    opened.current = true;
    // eslint-disable-next-line react-hooks/exhaustive-deps -- setRange reads the address it is given
  }, [missing]);
  const widest = lastDays(92, timeZone);
  const widened = from === widest.from && to === widest.to;

  const removeRecord = () =>
    setAddress(
      (current) => {
        const next = new URLSearchParams(current);
        for (const name of RECORD_PARAMS) next.delete(name);
        // A type chosen before the chip came would come back hidden: the list is the whole log again.
        next.delete('filter[auditable_type]');
        return next;
      },
      { replace: true },
    );

  const rangeError = refusal?.['filter.date_to']?.[0] ?? refusal?.['filter.date_from']?.[0];
  const otherError = refusal && !rangeError ? Object.values(refusal)[0]?.[0] : undefined;

  const fields: FilterField[] = [
    { kind: 'dateRange', name: 'date', label: 'auditLog.range', error: rangeError },
    { kind: 'select', name: 'user_id', label: 'auditLog.user', options: (users.data ?? []).map((user) => ({ value: String(user.id), text: user.name })) },
    { kind: 'select', name: 'event', label: 'auditLog.event', options: EVENTS.map((event) => ({ value: event, label: `status.audit_event.${event}` })) },
  ];
  // The record's chip stands for its type: the type select hides while it shows.
  if (!record) {
    const types = Object.keys(t('auditLog.types', { returnObjects: true }) as Record<string, string>);
    fields.push({ kind: 'select', name: 'auditable_type', label: 'auditLog.type', options: types.map((name) => ({ value: name, label: `auditLog.types.${name}` })) });
  }

  const chip = record && (
    <Tag.Root data-chip className='gap-1'>
      {record.label ? t('auditLog.chip', { label: record.label }) : t('auditLog.chipOf', { type: t(`auditLog.types.${record.type}`, { defaultValue: record.type }), id: record.id })}
      <CompactButton.Root variant='ghost' size='medium' aria-label={t('auditLog.removeChip')} onClick={removeRecord}>
        <CompactButton.Icon as={RiCloseLine} />
      </CompactButton.Root>
    </Tag.Root>
  );

  return (
    <ListPage
      header={<PageHeader title={t('auditLog.title')} line={t('auditLog.line')} />}
      message={otherError && <FailureAlert error={null}>{otherError}</FailureAlert>}
      toolbar={
        <div className='flex flex-wrap items-center gap-2'>
          <FilterBar fields={fields} />
          {chip}
        </div>
      }
      table={
        !missing && (
          <DataTable<AuditRow>
            caption='auditLog.caption'
            columns={auditColumns((ability) => holds(me.data, ability))}
            source={{
              queryKey: auditLogsQueryKey,
              endpoint: '/api/v1/audit-logs',
              params: record ? { 'filter[auditable_type]': record.type, 'filter[auditable_id]': record.id } : undefined,
            }}
            defaultSort='-created_at'
            urlFilters
            expand={view}
            onFilterRefused={setRefusal}
            empty={{
              text: 'auditLog.empty',
              action: !widened && (
                <Button.Root variant='neutral' mode='stroke' size='small' onClick={() => setRange(92)}>
                  {t('auditLog.widen')}
                </Button.Root>
              ),
            }}
          />
        )
      }
    />
  );
}

import { RiDeleteBinLine, RiLock2Line, RiLockLine, RiLockUnlockLine } from '@remixicon/react';
import { useQueryClient } from '@tanstack/react-query';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useLocation, useNavigate } from 'react-router';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import type { Column, RowAction } from '@/components/shared/data-table/data-table';
import { DataTable } from '@/components/shared/data-table/data-table';
import { PaneHeader } from '@/components/shared/layout/list-page';
import { StateBlock } from '@/components/shared/state-block';
import { StatusBadge } from '@/components/shared/status-badge';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import * as LinkButton from '@/components/ui/link-button';
import { ApiError } from '@/lib/api';
import { formatDate } from '@/lib/date';
import { periodsQueryKey, useDeleteYear, usePeriodLock, type FiscalYear, type Period } from './api';
import { CloseYearDialog } from './CloseYearDialog';

// The end pane of S2-04: the chosen year's strip (its name, dates, status, the closing entry when
// closed, "حذف السنة" at its end), then its periods in order, each with its status and at most one
// action (V-06): "إقفال" on the first open period, "فتح" on the last locked one, each after a
// ConfirmDialog that names the dates and the drafts dated in the period, from the server's row. A closed
// year offers none of them. "إقفال السنة" (`periods.lock`, an open year) opens CloseYearDialog on the
// server's preview. On a phone the pane is the page of `/fiscal-years/:id`, with a back arrow.

type Asking = { kind: 'lock' | 'unlock'; period: Period } | { kind: 'delete' } | { kind: 'close' };

export function PeriodsPane({
  year,
  loading,
  failed,
  manage,
  lock,
}: {
  year: FiscalYear | undefined;
  loading: boolean;
  failed?: { retry: () => void; retrying: boolean };
  manage: boolean;
  lock: boolean;
}) {
  const { t } = useTranslation();
  const heading = useId();
  const { search, state } = useLocation();
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  // The question stays while its dialog closes, so the closing dialog keeps its words and the focus its row.
  const [asking, setAsking] = useState<(Asking & { open: boolean }) | null>(null);
  const periodLock = usePeriodLock();
  const remove = useDeleteYear();
  const caption = t('fiscalYears.periods.caption');

  const fromList = (state as { fromList?: boolean } | null)?.fromList === true;
  const back = {
    to: `/fiscal-years${search}`,
    label: t('fiscalYears.pane.back'),
    onClick: fromList ? () => void navigate(-1) : undefined,
  };

  if (!year) {
    return (
      <section aria-labelledby={heading} className='flex flex-col gap-4'>
        <PaneHeader id={heading} title={t('fiscalYears.periods.caption')} back={back} />
        {loading ? (
          <StateBlock state='loading' shape='table' />
        ) : failed ? (
          <StateBlock state='error' message={t('fiscalYears.pane.loadError')} onRetry={failed.retry} retrying={failed.retrying} />
        ) : (
          <StateBlock state='empty' text={t('fiscalYears.pane.choose')} />
        )}
      </section>
    );
  }

  const open = year.status === 'open';
  const source = {
    queryKey: [...periodsQueryKey, year.id],
    endpoint: '/api/v1/periods',
    params: { 'filter[fiscal_year_id]': String(year.id) },
  };
  // The year's periods as the table read them (one call, in order): the first open one locks, the last locked one opens.
  const listed = () => {
    const answer = queryClient.getQueriesData<{ data: Period[] }>({ queryKey: source.queryKey }).find(([, data]) => data)?.[1];
    return answer?.data ?? [];
  };
  const actionOf = (period: Period): RowAction<Period>[] => {
    const periods = listed();
    if (period.id === periods.find((p) => p.status === 'open')?.id) {
      return [
        {
          key: 'lock',
          label: 'fiscalYears.periods.lock',
          icon: RiLockLine,
          onSelect: (row) => !periodLock.isPending && setAsking({ kind: 'lock', period: row, open: true }),
        },
      ];
    }
    if (period.id === periods.findLast((p) => p.status === 'locked')?.id) {
      return [
        {
          key: 'unlock',
          label: 'fiscalYears.periods.unlock',
          icon: RiLockUnlockLine,
          onSelect: (row) => !periodLock.isPending && setAsking({ kind: 'unlock', period: row, open: true }),
        },
      ];
    }
    return [];
  };

  const columns: Column<Period>[] = [
    {
      key: 'number',
      header: 'fiscalYears.periods.number',
      type: 'code',
      width: 'xs',
    },
    { key: 'name', header: 'fiscalYears.periods.name', type: 'text' },
    {
      key: 'status',
      header: 'fiscalYears.periods.status',
      type: 'status',
      status: 'period',
    },
    { key: 'start_date', header: 'fiscalYears.periods.start', type: 'date' },
    { key: 'end_date', header: 'fiscalYears.periods.end', type: 'date' },
    { key: 'drafts_count', header: 'fiscalYears.periods.drafts', type: 'code' },
    {
      key: 'locked_by.name',
      header: 'fiscalYears.periods.lockedBy',
      type: 'text',
    },
    {
      key: 'locked_at',
      header: 'fiscalYears.periods.lockedAt',
      type: 'moment',
    },
  ];
  if (lock && open)
    columns.push({
      key: 'actions',
      header: 'fiscalYears.periods.actions',
      type: 'actions',
      actions: actionOf,
    });

  const dates = (row: { start_date: string; end_date: string }) => ({
    from: formatDate(row.start_date),
    to: formatDate(row.end_date),
  });
  const refusal = (error: unknown) => (error instanceof ApiError && error.status !== 0 ? error.message : undefined);
  const period = asking && (asking.kind === 'lock' || asking.kind === 'unlock') ? asking.period : null;
  const closeAsking = () => {
    setAsking((question) => question && { ...question, open: false });
    periodLock.reset();
    remove.reset();
  };

  return (
    <section aria-labelledby={heading} className='flex flex-col gap-4'>
      <PaneHeader
        id={heading}
        title={t('fiscalYears.pane.title', { name: year.name })}
        back={back}
        action={
          open &&
          (lock || manage) && (
            <div className='flex flex-wrap items-center gap-2'>
              {lock && (
                <Button.Root variant='neutral' mode='stroke' size='small' onClick={() => setAsking({ kind: 'close', open: true })}>
                  <Button.Icon as={RiLock2Line} />
                  {t('fiscalYears.pane.close')}
                </Button.Root>
              )}
              {manage && (
                <Button.Root variant='error' mode='stroke' size='small' onClick={() => !remove.isPending && setAsking({ kind: 'delete', open: true })}>
                  <Button.Icon as={RiDeleteBinLine} />
                  {t('fiscalYears.pane.delete')}
                </Button.Root>
              )}
            </div>
          )
        }
        details={
          <>
            <span>{t('fiscalYears.pane.dates', dates(year))}</span>
            <StatusBadge kind='year' state={year.status} />
            {year.closing_entry && (
              <span className='flex items-center gap-1'>
                {t('fiscalYears.pane.closingEntry')}
                <LinkButton.Root variant='primary' size='medium' underline asChild>
                  <Link to={`/journal-entries/${year.closing_entry.id}`}>
                    <bdi dir='ltr'>{year.closing_entry.number}</bdi>
                  </Link>
                </LinkButton.Root>
              </span>
            )}
          </>
        }
      />
      <DataTable<Period>
        // Another year starts on its own list.
        key={year.id}
        caption='fiscalYears.periods.caption'
        columns={columns}
        source={source}
        empty={{ text: 'fiscalYears.periods.empty' }}
      />
      <ConfirmDialog
        open={period !== null && asking?.open === true}
        onOpenChange={(next) => !next && closeAsking()}
        title={period ? t(asking?.kind === 'lock' ? 'fiscalYears.periods.lockTitle' : 'fiscalYears.periods.unlockTitle', { name: period.name }) : ''}
        body={
          period &&
          (asking?.kind === 'lock' ? (
            <>
              {t('fiscalYears.periods.lockBody', dates(period))}
              {period.drafts_count > 0 && (
                <>
                  {' '}
                  {t('fiscalYears.periods.draftsCount', {
                    count: period.drafts_count,
                  })}
                </>
              )}
            </>
          ) : (
            t('fiscalYears.periods.unlockBody', dates(period))
          ))
        }
        confirmLabel={t(asking?.kind === 'lock' ? 'fiscalYears.periods.lock' : 'fiscalYears.periods.unlock')}
        onConfirm={async () => {
          const kind = asking?.kind;
          await periodLock.mutateAsync({
            period: period!,
            lock: kind === 'lock',
          });
          toast.show({
            message: t(kind === 'lock' ? 'fiscalYears.periods.locked' : 'fiscalYears.periods.unlocked', { name: period!.name }),
          });
        }}
        // The menu item is gone and a period's row takes no focus: the row's menu button does.
        returnFocus={() => document.querySelector<HTMLElement>(`table[aria-label="${caption}"] tr[data-row-id="${period?.id ?? ''}"] button`)}
        error={refusal(periodLock.error)}
      />
      {asking?.kind === 'close' && <CloseYearDialog year={year} onClose={() => setAsking(null)} />}
      <ConfirmDialog
        open={asking?.kind === 'delete' && asking.open}
        onOpenChange={(next) => !next && closeAsking()}
        title={t('fiscalYears.pane.deleteTitle', { name: year.name })}
        body={t('fiscalYears.pane.deleteBody')}
        confirmLabel={t('fiscalYears.pane.delete')}
        tone='error'
        onConfirm={async () => {
          await remove.mutateAsync(year);
          toast.show({
            message: t('fiscalYears.pane.deleted', { name: year.name }),
          });
          // On a phone the pane was pushed from the list: going back leaves one list entry in the history.
          if (fromList) void navigate(-1);
          else void navigate(`/fiscal-years${search}`, { replace: true });
        }}
        // The year is gone: the focus goes to the years table.
        returnFocus={() => document.querySelector<HTMLElement>(`table[aria-label="${t('fiscalYears.list.caption')}"] tbody tr[data-row-id]`)}
        error={refusal(remove.error)}
      />
    </section>
  );
}

import { RiCloseLine, RiDeleteBinLine, RiDownloadLine, RiPrinterLine, type RemixiconComponentType } from '@remixicon/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import * as CompactButton from '@/components/ui/compact-button';
import { bottomBar } from '@/lib/bottom-bar';

// The bulk bar of DataTable (R1 region 5, screens S3 section 1.1): it floats over the bottom of the
// table while rows are ticked, with the count, the actions the screen passed and "إلغاء التحديد".
// Only the safe actions exist (rules: a bulk action never posts, approves, reverses or moves a
// cheque), so a screen names one of the three keys and cannot pass anything else. After a run the
// bar says how many were done and names each row that failed with the server's message.

/** The three safe bulk actions of S3 section 1.1; their word, icon and tone are fixed here. */
export type BulkKey = 'print' | 'export' | 'deleteDrafts';

/** What a run reports: the rows the server refused, each with its message. Nothing: all done. */
export type BulkResult = { failed: { id: number | string; message: string }[] } | void;

export type BulkAction<Row extends { id: number | string }> = {
  key: BulkKey;
  /** For example: every ticked row is a draft. Disabled when false. */
  enabled?: (rows: Row[]) => boolean;
  run: (ids: Row['id'][], rows: Row[]) => Promise<BulkResult>;
};

const idsOf = (ids: (number | string)[]) => ids.map(String).sort().join(',');

const LOOK: Record<BulkKey, { icon: RemixiconComponentType; tone: 'neutral' | 'error' }> = {
  print: { icon: RiPrinterLine, tone: 'neutral' },
  export: { icon: RiDownloadLine, tone: 'neutral' },
  deleteDrafts: { icon: RiDeleteBinLine, tone: 'error' },
};

/** `ids`: the ticked rows it reports on; a new selection hides it. */
type Report = { ids: string; done: number; failed: { label: string; message: string }[] };

type BulkBarProps<Row extends { id: number | string }> = {
  rows: Row[];
  actions: BulkAction<Row>[];
  /** The row's name in the report: its first column. */
  label: (row: Row) => string;
  onClear: () => void;
  /** After a run: the rows that failed stay ticked; a delete reloads the list. */
  onSettled: (failed: Row['id'][], reload: boolean) => void;
};

export function BulkBar<Row extends { id: number | string }>({ rows, actions, label, onClear, onSettled }: BulkBarProps<Row>) {
  const { t } = useTranslation();
  const [busy, setBusy] = useState(false);
  const [confirming, setConfirming] = useState(false);
  const [report, setReport] = useState<Report | null>(null);

  const execute = async (action: BulkAction<Row>) => {
    setBusy(true);
    setReport(null);
    let failed: { id: Row['id']; message: string }[];
    try {
      failed = ((await action.run(rows.map((row) => row.id), rows)) || { failed: [] }).failed as typeof failed;
    } catch (error) {
      const message = (error as { message?: string } | null)?.message || t('table.bulk.failed');
      failed = rows.map((row) => ({ id: row.id, message }));
    } finally {
      setBusy(false);
    }
    const byId = new Map(rows.map((row) => [row.id, row]));
    if (failed.length > 0) {
      setReport({
        ids: idsOf(failed.map((f) => f.id)),
        done: rows.length - failed.length,
        failed: failed.map((f) => ({ label: byId.has(f.id) ? label(byId.get(f.id)!) : String(f.id), message: f.message })),
      });
    } else if (action.key === 'deleteDrafts') {
      toast.show({ message: t('table.bulk.deleted', { count: rows.length }), tone: 'success' });
    }
    onSettled(
      failed.map((f) => f.id),
      action.key === 'deleteDrafts',
    );
  };

  const remove = actions.find((action) => action.key === 'deleteDrafts');

  return (
    <div
      ref={bottomBar}
      role='toolbar'
      aria-label={t('table.bulk.label')}
      aria-busy={busy || undefined}
      className='sticky bottom-4 z-10 mx-auto -mt-16 mb-4 flex w-fit max-w-full flex-col gap-1 rounded-xl bg-bg-white-0 p-1.5 shadow-regular-md ring-1 ring-stroke-soft-200 ring-inset'
    >
      <div className='flex flex-wrap items-center justify-center gap-1'>
        <span className='px-2.5 text-label-sm whitespace-nowrap'>{t('table.bulk.count', { count: rows.length })}</span>
        <span className='h-5 w-px bg-stroke-soft-200' aria-hidden />
        {actions.map((action) => {
          const look = LOOK[action.key];
          return (
            <Button.Root
              key={action.key}
              variant={look.tone === 'error' ? 'error' : 'neutral'}
              mode='ghost'
              size='xsmall'
              disabled={busy || (action.enabled ? !action.enabled(rows) : false)}
              title={action.key === 'deleteDrafts' && action.enabled && !action.enabled(rows) ? t('table.bulk.draftsOnly') : undefined}
              onClick={() => (action.key === 'deleteDrafts' ? setConfirming(true) : void execute(action))}
            >
              <Button.Icon as={look.icon} />
              {t(`table.bulk.${action.key}`)}
            </Button.Root>
          );
        })}
        <span className='h-5 w-px bg-stroke-soft-200' aria-hidden />
        <CompactButton.Root variant='ghost' size='large' aria-label={t('table.bulk.clear')} onClick={onClear} disabled={busy}>
          <CompactButton.Icon as={RiCloseLine} />
        </CompactButton.Root>
      </div>
      {report && report.ids === idsOf(rows.map((row) => row.id)) && (
        <div role='status' className='flex flex-col gap-1 border-t border-stroke-soft-200 px-2.5 pt-2 pb-1 text-paragraph-sm'>
          <p className='num text-label-sm text-text-strong-950'>{t('table.bulk.report', { done: report.done, failed: report.failed.length })}</p>
          <ul className='flex flex-col gap-0.5 text-error-base'>
            {report.failed.map((f, i) => (
              <li key={i}>
                <bdi>{f.label}</bdi>: <bdi>{f.message}</bdi>
              </li>
            ))}
          </ul>
        </div>
      )}
      {remove && (
        <ConfirmDialog
          open={confirming}
          onOpenChange={setConfirming}
          tone='error'
          title={t('table.bulk.confirmTitle')}
          body={t('table.bulk.confirmBody', { count: rows.length })}
          confirmLabel={t('table.bulk.deleteDrafts')}
          onConfirm={() => execute(remove)}
        />
      )}
    </div>
  );
}

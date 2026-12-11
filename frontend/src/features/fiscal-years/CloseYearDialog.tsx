import { useTranslation } from 'react-i18next';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { BASE_PLACES } from '@/components/shared/data-table/columns';
import { StateBlock } from '@/components/shared/state-block';
import { toast } from '@/components/shared/toast';
import { ApiError } from '@/lib/api';
import { formatDate } from '@/lib/date';
import { formatMoney } from '@/lib/money';
import { useMe } from '@/lib/permissions';
import { useClosePreview, useCloseYear, type ClosePreview, type FiscalYear } from './api';

// "إقفال السنة" of S2-04 (part 3, V-07): the server's preview says what will be booked (the closing
// entry on the year's last day and the year's result, or no entry when no revenue or expense has a
// balance, decision 127) and its checks, each passed or failed by name: the open periods, an earlier
// year still open, the trial balance's difference, and, when those pass and `can_close` is still
// false, the closing lines that posting would refuse. The button is shut until `can_close`; the focus
// starts on "إلغاء". A refusal of the close (the books moved since the preview) stays in the dialog.
// Nothing is calculated here: every figure and flag is the API's.

type Check = { ok: boolean; text: string };

export function CloseYearDialog({ year, onClose }: { year: FiscalYear; onClose: () => void }) {
  const { t } = useTranslation();
  const preview = useClosePreview(year);
  const close = useCloseYear();
  const code = useMe().data?.company?.base_currency_code ?? '';
  const money = (amount: string) => formatMoney(amount, BASE_PLACES[code] ?? 4);

  const checksOf = (p: ClosePreview): Check[] => {
    const balanced = !/[1-9]/.test(p.trial_balance_difference);
    const list: Check[] = [
      { ok: p.all_periods_locked, text: p.all_periods_locked ? t('fiscalYears.close.periodsLocked') : t('fiscalYears.close.periodsOpen', { names: p.open_periods.join(t('fiscalYears.close.separator')) }) },
      { ok: !p.earlier_open_year, text: p.earlier_open_year ? t('fiscalYears.close.earlierOpen', { name: p.earlier_open_year.name }) : t('fiscalYears.close.noEarlier') },
      { ok: balanced, text: balanced ? t('fiscalYears.close.balanced') : t('fiscalYears.close.difference', { amount: money(p.trial_balance_difference) }) },
    ];
    // The year's own checks pass and the server still says no: the closing lines fail posting's checks.
    if (!p.can_close && list.every((check) => check.ok)) list.push({ ok: false, text: t('fiscalYears.close.linesRefused') });
    return list;
  };

  const p = preview.data;
  const loss = p?.net_result.startsWith('-') ?? false;
  // Revenue and expense that cancel out still have closing lines, with no result (decision 127).
  const even = p !== undefined && !/[1-9]/.test(p.net_result);
  const body = !p
    ? t('fiscalYears.close.reading')
    : p.lines_count === 0
      ? t('fiscalYears.close.noEntry')
      : t(even ? 'fiscalYears.close.bodyEven' : loss ? 'fiscalYears.close.bodyLoss' : 'fiscalYears.close.bodyProfit', { date: formatDate(year.end_date), amount: money(p.net_result.replace(/^-/, '')) });

  return (
    <ConfirmDialog
      open
      onOpenChange={(next) => !next && onClose()}
      title={t('fiscalYears.close.title', { name: year.name })}
      body={body}
      checks={p && { label: t('fiscalYears.close.checks'), items: checksOf(p) }}
      details={
        p ? undefined : preview.isError ? (
          <StateBlock state='error' message={t('fiscalYears.close.previewFailed')} onRetry={() => void preview.refetch()} retrying={preview.isFetching} />
        ) : (
          <StateBlock state='loading' shape='form' />
        )
      }
      disabled={!p?.can_close}
      confirmLabel={t('fiscalYears.close.confirm')}
      onConfirm={async () => {
        await close.mutateAsync(year);
        toast.show({ message: t('fiscalYears.close.done', { name: year.name }) });
      }}
      error={close.error instanceof ApiError && close.error.status !== 0 ? close.error.message : undefined}
    />
  );
}

import { useTranslation } from 'react-i18next';
import { cn } from '@/utils/cn';

// UsageMeter (ui-prompts 1.4 "the meter list of S5-01 and S5-06", lookahead Q-10-12): one count used
// against its plan's limit, as the API gives both. The name and "3 من 5" on one line, a bar under them
// that fills from the start side, and "وصلت إلى الحد" in words at the limit, so the colour only repeats
// it. An empty limit is "بلا حد" with no bar. The bar's length is drawn from the two counts; no figure
// on it is worked out here.

export type UsageMeterProps = {
  label: string;
  used: number;
  /** Null: the plan has no limit. */
  limit: number | null;
};

export function UsageMeter({ label, used, limit }: UsageMeterProps) {
  const { t } = useTranslation();
  const full = limit !== null && used >= limit;
  const figure = limit === null ? t('widgets.usage.unlimited') : t('widgets.usage.of', { used, limit });
  return (
    <div className='flex min-w-0 flex-col gap-2'>
      <div className='flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1'>
        <span className='text-label-sm text-text-strong-950'>{label}</span>
        <span className='flex items-baseline gap-2 text-paragraph-sm text-text-sub-600'>
          {full && <span className='text-label-xs text-warning-base'>{t('widgets.usage.full')}</span>}
          <span className='tabular-nums'>{figure}</span>
        </span>
      </div>
      {limit !== null && (
        <div
          role='meter'
          aria-label={label}
          aria-valuemin={0}
          aria-valuemax={limit}
          aria-valuenow={Math.min(used, limit)}
          aria-valuetext={figure}
          className='h-2 w-full overflow-hidden rounded-full bg-bg-soft-200'
        >
          <div
            className={cn('h-full rounded-full', full ? 'bg-warning-base' : 'bg-primary-base')}
            style={{ width: `${limit === 0 ? 100 : Math.min(100, (used / limit) * 100)}%` }}
          />
        </div>
      )}
    </div>
  );
}

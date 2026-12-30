import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import * as Badge from '@/components/ui/badge';
import * as Label from '@/components/ui/label';
import * as Switch from '@/components/ui/switch';
import { useMe } from '@/lib/permissions';
import { cn } from '@/utils/cn';

// The statistics strip (screens S3, 1.1; R1 region 3): up to four figures of a list, a report or the
// dashboard, in one inset tray of raised tiles: two a row on a phone, four from lg (a
// shorter strip keeps the same tile width). A page piece, not one of the 14 shared components.
// Every figure arrives from the API already calculated and formatted; the strip only places it.

export type StatFigure = {
  key: string;
  /** The figure's Arabic label, from ar.json. */
  label: string;
  /** As the API gives it, already in the currency's places: "184,250.00", "128", "-30.25". */
  value: string;
  /** The currency or the unit, when the figure is an amount. */
  unit?: string;
  /**
   * Against the range of the same length just before the filtered one. `change` is the API's
   * percentage string ("+12.5%"), null when the previous figure is zero. `tone` says whether the
   * change is good for the business (more overdue is bad), and colours it with its sign.
   */
  comparison?: { change: string | null; tone: 'good' | 'bad' | 'neutral' };
  /** In place of a comparison, for a figure "as of today" (overdue, cheques in hand). */
  note?: string;
  /** Choosing the figure sets the list's filter it counts (S3-01's "تجاوزوا حد الائتمان"): the tile is then a button. */
  onSelect?: () => void;
};

/** A figure of `meta.stats` (screens S3, 1.1), as the API gives it: `previous` is null when it has no comparison. */
export type StatValue = { value: string | number; previous: string | number | null; change: string | null };

/**
 * The comparison of a figure that is better when it grows: the API's change with its sign and "%", green up and
 * red down; none for a figure as of today, or a list with no range to compare.
 */
export function growth({ previous, change }: StatValue): StatFigure['comparison'] {
  if (previous === null) return undefined;
  if (change === null) return { change, tone: 'neutral' };
  const moved = /[1-9]/.test(change);
  const down = change.startsWith('-');
  return { change: `${moved && !down ? '+' : ''}${change}%`, tone: !moved ? 'neutral' : down ? 'bad' : 'good' };
}

const BADGE_COLOR = { good: 'green', bad: 'red', neutral: 'gray' } as const;

const tray = 'grid grid-cols-2 gap-1.5 lg:grid-cols-4 rounded-2xl bg-bg-weak-50 p-1.5 ring-1 ring-stroke-soft-200 ring-inset';
const tile = 'flex min-w-0 flex-col gap-1 rounded-xl bg-bg-white-0 px-4 py-3.5 shadow-regular-xs ring-1 ring-stroke-soft-200 ring-inset';

/** What the figures are of, above the tray (a report's account: its code and name, and its type softer). */
export type StripTitle = { main: ReactNode; note?: string };

function Title({ title }: { title: StripTitle }) {
  return (
    <p className='flex flex-wrap items-baseline gap-x-2 text-label-md text-text-strong-950'>
      {title.main}
      {title.note && <span className='text-paragraph-sm text-text-sub-600'>{title.note}</span>}
    </p>
  );
}

export function StatsStrip({ label, figures, title, className }: { label: string; figures: StatFigure[]; title?: StripTitle; className?: string }) {
  const { t } = useTranslation();
  // A fifth figure is a mistake of the screen: loud in development, the first four in production.
  if (figures.length > 4 && import.meta.env.DEV) throw new Error('StatsStrip shows at most four figures');
  if (figures.length === 0) return null;
  const strip = (
    <dl role='group' aria-label={label} className={cn(tray, className)}>
      {figures.slice(0, 4).map((figure) => (
        <div key={figure.key} className={cn(tile, figure.onSelect && 'relative hover:bg-bg-weak-50')}>
          <dt className='truncate text-paragraph-sm text-text-sub-600'>
            {figure.onSelect ? (
              // The whole tile is the button's target; the label names it.
              <button type='button' onClick={figure.onSelect} className='rounded-xl text-start after:absolute after:inset-0 after:rounded-xl focus-visible:outline-none focus-visible:after:focus-ring'>
                {figure.label}
              </button>
            ) : (
              figure.label
            )}
          </dt>
          <dd className='flex flex-wrap items-baseline gap-x-1.5'>
            <span dir='ltr' className='num text-title-h6 text-text-strong-950 sm:text-title-h5'>
              {figure.value}
            </span>
            {figure.unit && <span className='text-paragraph-xs text-text-soft-400'>{figure.unit}</span>}
          </dd>
          {figure.comparison ? (
            <dd className='mt-0.5 flex flex-wrap items-center gap-1.5 text-paragraph-xs text-text-sub-600'>
              <Badge.Root variant='lighter' size='small' color={BADGE_COLOR[figure.comparison.tone]}>
                {figure.comparison.change === null ? (
                  '—'
                ) : (
                  <bdi dir='ltr' className='num'>
                    {figure.comparison.change}
                  </bdi>
                )}
              </Badge.Root>
              <span>{t('foundations.strip.comparison')}</span>
            </dd>
          ) : (
            figure.note && <dd className='mt-0.5 text-paragraph-xs text-text-sub-600'>{figure.note}</dd>
          )}
        </div>
      ))}
    </dl>
  );
  if (!title) return strip;
  return (
    <div className='flex flex-col gap-2'>
      <Title title={title} />
      {strip}
    </div>
  );
}

/** The strip's shape while its figures load: the same tray and tiles, empty. */
export function StatsStripSkeleton({ count = 4, title = false, className }: { count?: 1 | 2 | 3 | 4; title?: boolean; className?: string }) {
  const { t } = useTranslation();
  const strip = (
    <div data-testid='stats-strip-skeleton' aria-busy='true' className={cn(tray, className)}>
      <span className='sr-only'>{t('state.loading')}</span>
      {Array.from({ length: count }, (_, index) => (
        <div key={index} className={cn(tile, 'gap-2.5')} aria-hidden>
          <div className='h-3 w-20 rounded-md bg-bg-soft-200' />
          <div className='h-6 w-28 rounded-md bg-bg-soft-200' />
          <div className='h-3 w-24 rounded-md bg-bg-soft-200' />
        </div>
      ))}
    </div>
  );
  if (!title) return strip;
  return (
    <div className='flex flex-col gap-2'>
      <div aria-hidden className='h-5 w-56 rounded-md bg-bg-soft-200' />
      {strip}
    </div>
  );
}

/**
 * The switch "عرض الإحصاءات" of a list (screens S3, 1.1): on until the user turns it off, kept in this
 * browser per user and per list. Returns whether the strip shows, and the switch for the toolbar.
 */
export function useStatsSwitch(list: string): [boolean, ReactNode] {
  const { t } = useTranslation();
  const user = useMe().data?.user.id;
  const key = `stats:${user ?? ''}:${list}`;
  const [changed, setChanged] = useState<{ key: string; on: boolean } | null>(null);
  let on = true;
  if (changed?.key === key) on = changed.on;
  // Until /me answers there is no user to read the choice for: on, and a change is kept for this visit only.
  else if (user !== undefined) {
    try {
      on = localStorage.getItem(key) !== 'off';
    } catch {
      // Storage refused (a private window): the strip shows.
    }
  }
  const toggle = (next: boolean) => {
    setChanged({ key, on: next });
    if (user === undefined) return;
    try {
      if (next) localStorage.removeItem(key);
      else localStorage.setItem(key, 'off');
    } catch {
      // Kept for this visit only.
    }
  };
  const control = (
    <Label.Root className='flex items-center gap-2 whitespace-nowrap text-paragraph-sm'>
      <Switch.Root checked={on} onCheckedChange={toggle} />
      {t('foundations.strip.show')}
    </Label.Root>
  );
  return [on, control];
}

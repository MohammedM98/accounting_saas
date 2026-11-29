import * as Badge from '@/components/ui/badge';
import { cn } from '@/utils/cn';

export type Stat = {
  label: string;
  value: string;
  unit?: string;
  change: string;
  note: string;
  tone: 'up' | 'down' | 'neutral';
};

// An inset tray holding raised tiles: two surface steps give the figures depth. Figures arrive already calculated.
export function StatsStrip({ stats }: { stats: Stat[] }) {
  return (
    <dl className='grid grid-cols-2 gap-1.5 rounded-2xl bg-bg-weak-50 p-1.5 ring-1 ring-inset ring-stroke-soft-200 lg:grid-cols-4'>
      {stats.map((stat) => (
        <div key={stat.label} className='rounded-xl bg-bg-white-0 px-4 py-3.5 shadow-regular-xs ring-1 ring-inset ring-stroke-soft-200'>
          <dt className='text-paragraph-sm text-text-sub-600'>{stat.label}</dt>
          <dd className='mt-1 flex flex-wrap items-baseline gap-x-1.5'>
            <span className='num text-title-h6 sm:text-title-h5'>{stat.value}</span>
            {stat.unit && <span className='text-paragraph-xs text-text-soft-400'>{stat.unit}</span>}
          </dd>
          <dd className='mt-1.5 flex flex-wrap items-center gap-1.5 text-paragraph-xs text-text-sub-600'>
            <Badge.Root
              variant='lighter'
              size='small'
              color={stat.tone === 'up' ? 'green' : stat.tone === 'down' ? 'red' : 'gray'}
              className={cn('whitespace-nowrap', stat.change.match(/^[+-]/) && 'num')}
            >
              {stat.change}
            </Badge.Root>
            {stat.note}
          </dd>
        </div>
      ))}
    </dl>
  );
}

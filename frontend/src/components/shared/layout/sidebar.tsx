import { RiArrowLeftSLine, type RemixiconComponentType } from '@remixicon/react';
import { useId, type HTMLAttributes, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useLocation, type Location } from 'react-router';
import * as Badge from '@/components/ui/badge';
import * as LinkButton from '@/components/ui/link-button';
import { cn } from '@/utils/cn';

// The sidebar of the app shell (S1-06 part 1, R1 mirrored): the product name, the navigation in
// sections with muted labels, and the subscription card at the bottom. It draws what it is given:
// the shell (PK-00-P4-07) filters the navigation by ability and passes the labels already translated.

export type SidebarItem = {
  key: string;
  /** The item's Arabic label, from ar.json. */
  label: string;
  /** The route, with its query when two items share a path (`/returns?type=sales_return`). */
  to: string;
  icon: RemixiconComponentType;
  /** Drawn only when the API gives it; `label` says what is counted, for screen readers. */
  count?: { value: number; label: string };
};

export type SidebarSection = {
  key: string;
  /** None for the first section, which holds the dashboard alone. */
  label?: string;
  items: SidebarItem[];
};

/** From `GET /api/v1/me` `subscription` and `read_only`; null before PK-10, and then no card is drawn. */
export type SidebarSubscription = { kind: 'trial'; daysLeft: number } | { kind: 'read_only' };

type SidebarProps = {
  sections: SidebarSection[];
  subscription?: SidebarSubscription | null;
  /** The route of S5-01, given only to a user with `subscription.manage`. */
  subscriptionTo?: string;
  /** Drawn under the product name: the drawer puts the branch and year switch there on a phone. */
  header?: ReactNode;
  className?: string;
};

/** An item is current on its own path and the pages under it, and when its query, if any, matches. */
export function isCurrent(location: Pick<Location, 'pathname' | 'search'>, to: string): boolean {
  const url = new URL(to, 'http://shell');
  const onPath = location.pathname === url.pathname || location.pathname.startsWith(`${url.pathname}/`);
  if (!onPath) return false;
  const here = new URLSearchParams(location.search);
  return [...url.searchParams].every(([name, value]) => here.get(name) === value);
}

function NavItem({ item, current }: { item: SidebarItem; current: boolean }) {
  const Icon = item.icon;
  return (
    <li>
      <Link
        to={item.to}
        aria-current={current ? 'page' : undefined}
        className={cn(
          'touch-target relative flex h-9 items-center gap-2.5 rounded-lg px-3 text-label-sm text-text-sub-600',
          'transition-colors duration-200 ease-out hover:bg-bg-soft-200/60 hover:text-text-strong-950',
          current &&
            'bg-bg-white-0 text-text-strong-950 shadow-regular-xs ring-1 ring-stroke-soft-200 ring-inset hover:bg-bg-white-0',
        )}
      >
        {current && <span className='absolute -start-1 top-2 h-5 w-1 rounded-full bg-primary-base' aria-hidden />}
        <Icon className={cn('size-5 shrink-0', current ? 'text-primary-base' : 'text-text-soft-400')} aria-hidden />
        <span className='min-w-0 flex-1 truncate'>{item.label}</span>
        {item.count && (
          <Badge.Root variant='lighter' color='gray' size='medium'>
            <span className='num'>{item.count.value}</span>
            <span className='sr-only'> {item.count.label}</span>
          </Badge.Root>
        )}
      </Link>
    </li>
  );
}

function SubscriptionCard({ subscription, to }: { subscription: SidebarSubscription; to?: string }) {
  const { t } = useTranslation();
  const trial = subscription.kind === 'trial';
  return (
    <div className='rounded-xl bg-bg-white-0 p-3 shadow-regular-xs ring-1 ring-stroke-soft-200 ring-inset'>
      <p className='text-label-sm text-text-strong-950'>
        {t(trial ? 'shell.subscription.trialTitle' : 'shell.subscription.readOnlyTitle')}
      </p>
      <p className='mt-1 text-pretty text-paragraph-xs text-text-sub-600'>
        {trial ? t('shell.subscription.trialDays', { count: subscription.daysLeft }) : t('shell.subscription.readOnlyText')}
      </p>
      {to && (
        <LinkButton.Root asChild variant='black' size='small' underline className='mt-2'>
          <Link to={to}>
            {t(trial ? 'shell.subscription.view' : 'shell.subscription.renew')}
            <LinkButton.Icon as={RiArrowLeftSLine} className='mirror-rtl' />
          </Link>
        </LinkButton.Root>
      )}
    </div>
  );
}

function Frame({ className, ...rest }: HTMLAttributes<HTMLDivElement>) {
  return (
    <div className={cn('flex h-full w-66 shrink-0 flex-col gap-6 p-4', className)} {...rest} />
  );
}

export function Sidebar({ sections, subscription, subscriptionTo, header, className }: SidebarProps) {
  const { t } = useTranslation();
  const location = useLocation();
  // The drawer draws a second sidebar on a phone; each copy needs its own heading ids.
  const idPrefix = useId();
  const shown = sections.filter((section) => section.items.length > 0);
  // One current item: the longest match, so `/accounts` and `/accounts/12` never mark two items.
  const currentTo = shown
    .flatMap((section) => section.items.map((item) => item.to))
    .filter((to) => isCurrent(location, to))
    .sort((a, b) => b.length - a.length)[0];

  return (
    <Frame className={className}>
      <div className='flex flex-col gap-4'>
        <p className='flex h-9 items-center px-3 text-label-lg text-text-strong-950'>{t('app.name')}</p>
        {header}
      </div>

      <nav aria-label={t('shell.sidebar.label')} className='-mx-1 flex min-h-0 flex-1 flex-col gap-6 overflow-y-auto px-1'>
        {shown.map((section) => {
          const id = `${idPrefix}-section-${section.key}`;
          return (
            <div key={section.key}>
              {section.label && (
                <h2 id={id} className='mb-2 px-3 text-paragraph-xs text-text-soft-400'>
                  {section.label}
                </h2>
              )}
              <ul aria-labelledby={section.label ? id : undefined} className='flex flex-col gap-0.5'>
                {section.items.map((item) => (
                  <NavItem key={item.key} item={item} current={item.to === currentTo} />
                ))}
              </ul>
            </div>
          );
        })}
      </nav>

      {subscription && <SubscriptionCard subscription={subscription} to={subscriptionTo} />}
    </Frame>
  );
}

/** The sidebar's shape while `GET /api/v1/me` loads: the name, two sections of items, no text. */
export function SidebarSkeleton({ className }: { className?: string }) {
  const { t } = useTranslation();
  return (
    <Frame className={className} data-testid='sidebar-skeleton' aria-busy='true'>
      <span className='sr-only'>{t('shell.loading')}</span>
      <div className='flex h-9 items-center px-3' aria-hidden>
        <div className='h-4 w-24 rounded-md bg-bg-soft-200' />
      </div>
      {[4, 3].map((rows, section) => (
        <div key={section} className='flex flex-col gap-0.5' aria-hidden>
          <div className='mx-3 mb-2 h-3 w-16 rounded-md bg-bg-soft-200' />
          {Array.from({ length: rows }, (_, row) => (
            <div key={row} className='flex h-9 items-center gap-2.5 px-3'>
              <div className='size-5 rounded-md bg-bg-soft-200' />
              <div className='h-3 w-28 rounded-md bg-bg-soft-200' />
            </div>
          ))}
        </div>
      ))}
    </Frame>
  );
}

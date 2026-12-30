import { RiArrowLeftLine } from '@remixicon/react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import * as CompactButton from '@/components/ui/compact-button';
import { bottomBar } from '@/lib/bottom-bar';
import { cn } from '@/utils/cn';

// The list foundation (ui-prompts 1.3, R1): from top to bottom the page header, a refused action's
// message, the toolbar, the statistics strip, the table with the bulk bar floating over its bottom,
// and the pager at the panel's foot. A screen fills the regions; the foundation owns their order,
// spacing and phone behaviour. A region that is not given leaves nothing behind.

export type ListPageProps = {
  /** `PageHeader` (PK-00-P4-13): the title, and the main action when the toolbar has none. */
  header: ReactNode;
  /** A refused action of the page (a 409 such as `last_owner`), at the top under the header (conventions C6). */
  message?: ReactNode;
  /** The start of the toolbar: `FilterBar`, sort, the switch "عرض الإحصاءات". */
  toolbar?: ReactNode;
  /** The end of the toolbar: columns, export, then the one main action. */
  actions?: ReactNode;
  /** `StatsStrip`; left out when the user turns the statistics off. */
  strip?: ReactNode;
  /** `DataTable`, or its `StateBlock` while it loads, is empty or failed. */
  table: ReactNode;
  /** The bulk bar's contents while rows are ticked: the count, the safe actions, "إلغاء التحديد". */
  bulk?: ReactNode;
  /** Rows per page, the pages, go to page. */
  pager?: ReactNode;
  /**
   * The end pane of a two-pane list (S2-03, S2-04): the selected row's own list, beside the table on a
   * wide screen (under it below `2xl`, where the two tables would not fit side by side). Starts with its `PaneHeader`.
   */
  side?: ReactNode;
  /** On a phone a two-pane list shows one pane, as a page of its own: the table, or the side its route opened. */
  phonePane?: 'table' | 'side';
};

/**
 * The heading of a pane (an h2 that names its `<section>` by `id`); on a phone, the back link to the
 * first pane (`onClick` in its place, such as a step back in history); its one action at the end.
 */
export function PaneHeader({
  id,
  title,
  back,
  action,
  details,
}: {
  id: string;
  title: string;
  back?: { to: string; label: string; onClick?: () => void };
  action?: ReactNode;
  /** A quiet line under the title: the record's dates, its state, a link (S2-04's year). */
  details?: ReactNode;
}) {
  const header = (
    <div className='flex min-h-9 flex-wrap items-center gap-2'>
      {back && (
        <CompactButton.Root asChild variant='ghost' size='large' className='md:hidden'>
          <Link
            to={back.to}
            aria-label={back.label}
            onClick={(event) => {
              if (!back.onClick) return;
              event.preventDefault();
              back.onClick();
            }}
          >
            {/* Back points to the start: drawn for a left-to-right page, mirrored here to point right. */}
            <CompactButton.Icon as={RiArrowLeftLine} className='mirror-rtl' />
          </Link>
        </CompactButton.Root>
      )}
      <h2 id={id} tabIndex={-1} className='min-w-0 flex-1 text-label-md text-text-strong-950 outline-none'>
        <bdi>{title}</bdi>
      </h2>
      {action}
    </div>
  );
  if (!details) return header;
  return (
    <div className='flex flex-col gap-2'>
      {header}
      <div className='flex flex-wrap items-center gap-x-3 gap-y-1 text-paragraph-sm text-text-sub-600'>{details}</div>
    </div>
  );
}

/** The pager's foot: the weak grey band across the bottom of the panel, as wide as the panel. */
export function PagerFooter({ children }: { children: ReactNode }) {
  return (
    // The panel's content has px-4 (sm: px-5) and py-5; the foot runs out to its edges.
    <footer
      data-region='pager'
      className='-mx-4 -mb-5 mt-auto flex flex-wrap items-center justify-between gap-3 rounded-b-2xl border-t border-stroke-soft-200 bg-bg-weak-50 px-4 py-3 sm:-mx-5 sm:px-5'
    >
      {children}
    </footer>
  );
}

/** The page's column: regions 16 px apart, the pager pushed to the panel's foot on a short page. */
export const pageColumn = 'flex flex-1 flex-col gap-4';

export function ListPage({ header, message, toolbar, actions, strip, table, bulk, pager, side, phonePane = 'table' }: ListPageProps) {
  const { t } = useTranslation();
  // A phone showing the side pane shows it alone: the page's header and toolbar belong to the table.
  const sideAlone = side !== undefined && phonePane === 'side' && 'max-md:hidden';
  const tableRegion = (
    // The table scrolls sideways inside its region on a phone; the page never does.
    <div data-region='table' className={cn('min-w-0', bulk && 'pb-16', sideAlone)}>
      {table}
    </div>
  );
  return (
    <div className={pageColumn}>
      <div data-region='header' className={cn(sideAlone)}>
        {header}
      </div>
      {message && <div data-region='message'>{message}</div>}
      {(Boolean(toolbar) || Boolean(actions)) && (
        <div data-region='toolbar' className={cn('flex flex-wrap items-center gap-2', sideAlone)}>
          {toolbar}
          {actions && <div className='ms-auto flex flex-wrap items-center gap-2'>{actions}</div>}
        </div>
      )}
      {strip && <div data-region='strip'>{strip}</div>}
      {side === undefined ? (
        tableRegion
      ) : (
        <div data-region='panes' className='grid items-start gap-6 2xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]'>
          {tableRegion}
          <div data-region='side' className={cn('min-w-0 rounded-2xl p-4 ring-1 ring-stroke-soft-200 ring-inset', phonePane === 'table' && 'max-md:hidden', 'max-md:p-0 max-md:ring-0')}>
            {side}
          </div>
        </div>
      )}
      {bulk && (
        // Floats over the bottom of the table and follows the scroll while rows are ticked.
        <div
          ref={bottomBar}
          data-region='bulk'
          role='toolbar'
          aria-label={t('foundations.bulk.label')}
          className='sticky bottom-4 z-10 mx-auto -mt-16 mb-4 flex w-fit max-w-full flex-wrap items-center justify-center gap-1 rounded-xl bg-bg-white-0 p-1.5 shadow-regular-md ring-1 ring-stroke-soft-200 ring-inset'
        >
          {bulk}
        </div>
      )}
      {pager && <PagerFooter>{pager}</PagerFooter>}
    </div>
  );
}

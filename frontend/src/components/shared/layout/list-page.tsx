import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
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
};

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

export function ListPage({ header, message, toolbar, actions, strip, table, bulk, pager }: ListPageProps) {
  const { t } = useTranslation();
  return (
    <div className={pageColumn}>
      <div data-region='header'>{header}</div>
      {message && <div data-region='message'>{message}</div>}
      {(Boolean(toolbar) || Boolean(actions)) && (
        <div data-region='toolbar' className='flex flex-wrap items-center gap-2'>
          {toolbar}
          {actions && <div className='ms-auto flex flex-wrap items-center gap-2'>{actions}</div>}
        </div>
      )}
      {strip && <div data-region='strip'>{strip}</div>}
      {/* The table scrolls sideways inside its region on a phone; the page never does. */}
      <div data-region='table' className={cn('min-w-0', bulk && 'pb-16')}>
        {table}
      </div>
      {bulk && (
        // Floats over the bottom of the table and follows the scroll while rows are ticked.
        <div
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

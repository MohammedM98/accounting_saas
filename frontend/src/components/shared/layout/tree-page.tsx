import type { ReactNode } from 'react';
import { pageColumn } from './list-page';

// The tree foundation (ui-prompts 1.3, S2-01 part 1): the page header, the `FilterBar`, the table in
// tree mode, the count line under it, and the link to the next step of a flow (F2). A search turns
// the tree into a flat list in the same region; the foundation does not change for it.

export type TreePageProps = {
  /** `PageHeader` (PK-00-P4-13) with the one main action, "حساب جديد". */
  header: ReactNode;
  /** `FilterBar`: search, type, status, the date of the balances. */
  toolbar?: ReactNode;
  /** `DataTable` in tree mode, or its `StateBlock`. */
  tree: ReactNode;
  /** "5 حسابات رئيسية", from the API's count. */
  count?: ReactNode;
  /** "الخطوة التالية: …" of a flow. */
  footer?: ReactNode;
};

export function TreePage({ header, toolbar, tree, count, footer }: TreePageProps) {
  return (
    <div className={pageColumn}>
      <div data-region='header'>{header}</div>
      {toolbar && (
        <div data-region='toolbar' className='flex flex-wrap items-end gap-2'>
          {toolbar}
        </div>
      )}
      <div data-region='tree' className='min-w-0'>
        {tree}
      </div>
      {count && (
        <p data-region='count' className='-mt-1 text-paragraph-sm text-text-sub-600'>
          {count}
        </p>
      )}
      {footer && (
        <div data-region='footer' className='mt-auto flex justify-end border-t border-stroke-soft-200 pt-4'>
          {footer}
        </div>
      )}
    </div>
  );
}

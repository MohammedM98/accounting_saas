import { RiPrinterLine } from '@remixicon/react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { DocText } from '@/components/shared/doc-text';
import * as Button from '@/components/ui/button';
import { cn } from '@/utils/cn';
import { HeaderActions } from './form-page';
import { pageColumn } from './list-page';

// The document-view foundation (ui-prompts 1.3, S2-07 part 1, the pattern every document view
// copies): the page header with the state and the actions the API's `can` allows, then "طباعة" and
// "السجل"; the banners; the information grid; the lines; the totals at the end side; the related
// sections. A view writes nothing in place, so it has no bottom bar: on a phone the actions wrap
// under the title. The print sheet itself is `PrintLayout`, given as `sheet`; nothing that acts is printed.

export type DocumentViewPageProps = {
  /** `PageHeader` (PK-00-P4-13): the number, or "مسودة", and the `StatusBadge`. */
  header: ReactNode;
  /** What the API's `can` allows: "عكس القيد", "تعديل", "PDF". */
  actions?: ReactNode;
  /** "طباعة": shown when given. */
  onPrint?: () => void;
  /** The link "السجل", for `audit.view` only. */
  history?: ReactNode;
  /** "هذا القيد معكوس بالقيد …", "أنشأ هذا القيد مستند …". */
  banners?: ReactNode;
  /** `InfoGrid` of the document's head. */
  info: ReactNode;
  /** A read-only `DataTable` of the lines. */
  lines: ReactNode;
  /** `TotalsPanel` with the totals of the document's head. */
  totals?: ReactNode;
  /** The attachments (PK-07), the payments of an invoice, the entries a document made. */
  related?: ReactNode;
  /**
   * The document's `PrintLayout` sheet. It sits in the page out of sight and out of the reading order, so
   * "طباعة" and the browser's own Ctrl+P print it alone (print.css), never the screen.
   */
  sheet?: ReactNode;
};

export type InfoItem = { key: string; label: string; value: ReactNode; wide?: boolean };

/**
 * The document's head as label and value: a grid of three from lg, two from sm; on a phone a list of
 * rows with the label at the start and the value at the end. An empty value is "—".
 */
export function InfoGrid({ items }: { items: InfoItem[] }) {
  return (
    <dl className='grid gap-x-6 max-sm:divide-y max-sm:divide-stroke-soft-200 sm:grid-cols-2 sm:gap-y-4 lg:grid-cols-3'>
      {items.map((item) => (
        <div key={item.key} className={cn('flex min-w-0 justify-between gap-3 py-2.5 sm:flex-col sm:justify-start sm:gap-1 sm:py-0', item.wide && 'sm:col-span-full')}>
          <dt className='shrink-0 text-paragraph-sm text-text-sub-600'>{item.label}</dt>
          <dd className='min-w-0 text-end text-paragraph-sm text-text-strong-950 sm:text-start'>
            {item.value === null || item.value === undefined || item.value === '' || item.value === false ? <span className='text-text-soft-400'>—</span> : <DocText>{item.value}</DocText>}
          </dd>
        </div>
      ))}
    </dl>
  );
}

export function DocumentViewPage({ header, actions, onPrint, history, banners, info, lines, totals, related, sheet }: DocumentViewPageProps) {
  const { t } = useTranslation();
  // S2-07 part 1.1's order: "طباعة", then what `can` allows ("PDF", "عكس القيد", "تعديل"), then "السجل".
  const tools = (actions || onPrint || history) && (
    <>
      {onPrint && (
        <Button.Root type='button' variant='neutral' mode='stroke' size='small' onClick={onPrint}>
          <Button.Icon as={RiPrinterLine} />
          {t('foundations.view.print')}
        </Button.Root>
      )}
      {actions}
      {history}
    </>
  );

  return (
    <div className={pageColumn}>
      <div data-region='header' className='flex flex-wrap items-center justify-between gap-3'>
        <div className='flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1'>{header}</div>
        <HeaderActions actions={tools} />
      </div>
      {/* S2-07: no buttons, banners or links are printed; the print sheet states the status itself. */}
      {banners && (
        <div data-region='banners' className='flex flex-col gap-2 print:hidden'>
          {banners}
        </div>
      )}
      <div data-region='info'>{info}</div>
      <div data-region='lines' className='min-w-0'>
        {lines}
      </div>
      {totals && (
        <div data-region='totals' className='flex justify-end'>
          <div className='w-full max-w-sm'>{totals}</div>
        </div>
      )}
      {related && (
        <div data-region='related' className='flex flex-col gap-4'>
          {related}
        </div>
      )}
      {sheet && (
        <div className='hidden print:block' aria-hidden>
          {sheet}
        </div>
      )}
    </div>
  );
}

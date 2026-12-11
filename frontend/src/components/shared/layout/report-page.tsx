import { RiFilter3Line } from '@remixicon/react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import * as Button from '@/components/ui/button';
import * as Drawer from '@/components/ui/drawer';
import { PagerFooter, pageColumn } from './list-page';

// The report foundation (ui-prompts 1.3, R1 "Reports"): the page header with print and export, the
// report bar, the figure strip, the table with the API's totals row, and the pager when the report
// pages. A report takes no selection: there is no checkbox and no bulk bar, so no region for one.
//
// The report bar is the one every report copies (S2-09 part 1): the filters apply only on "عرض", so
// nothing reloads while the user is still choosing. On a phone it folds into one "تصفية" button that
// opens it as a sheet with "عرض" at its bottom.

export type ReportPageProps = {
  /** `PageHeader` (PK-00-P4-13) with print and export. */
  header: ReactNode;
  /**
   * The bar's fields, from start to end: dates and their quick choices, branch, cost center, currency
   * view, the subject. Controlled by the screen (the report's address holds them, S2-09): they move
   * between the bar and the phone's sheet, so they keep no value of their own.
   */
  filters: ReactNode;
  /** Runs the report with the bar's choices. */
  onApply: () => void;
  /** While the report runs: "عرض" is busy. */
  applying?: boolean;
  /** A refusal of the bar's choices (shown under its field): on a phone, where the bar is a closed sheet, said beside its button too. */
  refusal?: string;
  /** The figures of the report (`StatsStrip`), such as the account's opening and closing balance. */
  strip?: ReactNode;
  /** `DataTable` with the API's totals row and no checkbox column, or its `StateBlock`. */
  table: ReactNode;
  pager?: ReactNode;
};

function ApplyButton({ applying, wide = false }: { applying: boolean; wide?: boolean }) {
  const { t } = useTranslation();
  return (
    <Button.Root type='submit' variant='primary' mode='filled' size={wide ? 'medium' : 'small'} disabled={applying} aria-busy={applying} className={wide ? 'w-full' : undefined}>
      {t('foundations.report.apply')}
    </Button.Root>
  );
}

export function ReportPage({ header, filters, onApply, applying = false, refusal, strip, table, pager }: ReportPageProps) {
  const { t } = useTranslation();
  const [sheetOpen, setSheetOpen] = useState(false);
  const apply = (event: FormEvent) => {
    event.preventDefault();
    setSheetOpen(false);
    onApply();
  };

  return (
    <div className={pageColumn}>
      <div data-region='header'>{header}</div>
      <div data-region='filters'>
        {/* The fields live in one place at a time: the bar, or the sheet while it is open. */}
        {!sheetOpen && (
          <form onSubmit={apply} aria-label={t('foundations.report.bar')} className='flex flex-wrap items-end gap-3 max-md:hidden'>
            {filters}
            <ApplyButton applying={applying} />
          </form>
        )}
        <Drawer.Root open={sheetOpen} onOpenChange={setSheetOpen}>
          <Drawer.Trigger asChild>
            <Button.Root variant='neutral' mode='stroke' size='small' className='md:hidden'>
              <Button.Icon as={RiFilter3Line} />
              {t('foundations.report.filter')}
            </Button.Root>
          </Drawer.Trigger>
          <Drawer.Content aria-describedby={undefined}>
            <Drawer.Header>
              <Drawer.Title>{t('foundations.report.filter')}</Drawer.Title>
            </Drawer.Header>
            <form onSubmit={apply} aria-label={t('foundations.report.bar')} className='flex min-h-0 flex-1 flex-col'>
              <Drawer.Body className='flex flex-col gap-4 overflow-y-auto px-5 pb-5'>{filters}</Drawer.Body>
              <Drawer.Footer className='border-t'>
                <ApplyButton applying={applying} wide />
              </Drawer.Footer>
            </form>
          </Drawer.Content>
        </Drawer.Root>
        {refusal && !sheetOpen && (
          <p role='alert' className='mt-2 text-paragraph-xs text-error-base md:hidden'>
            {refusal}
          </p>
        )}
      </div>
      {strip && <div data-region='strip'>{strip}</div>}
      <div data-region='table' className='min-w-0'>
        {table}
      </div>
      {pager && <PagerFooter>{pager}</PagerFooter>}
    </div>
  );
}

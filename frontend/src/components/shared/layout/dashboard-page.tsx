import { useId, type ReactNode } from 'react';
import { pageColumn } from './list-page';

// The dashboard foundation (ui-prompts 1.3, R1 "Dashboard", S4-01 part 1): the page header, the
// filter row, the strip of figures, and a grid of widgets, two columns from lg and one on a phone, in
// the order given. The foundation draws each widget's panel and title; the widget itself is a file of
// `components/shared/widgets/` (PK-09) and draws only its chart, list or table view.

export type DashboardWidget = {
  key: string;
  /** The widget's Arabic title; a single-series chart is named by it (S4 1.3). */
  title: string;
  /** In the panel's corner: "عرض كجدول" on a chart. */
  action?: ReactNode;
  children: ReactNode;
};

export type DashboardPageProps = {
  /** `PageHeader` (PK-00-P4-13): a dashboard writes nothing, so it has no main action. */
  header: ReactNode;
  /** One `FilterBar`: the date range and the branch; changing either reloads the dashboard. */
  filters?: ReactNode;
  /** `StatsStrip` of the headline figures. */
  strip?: ReactNode;
  widgets: DashboardWidget[];
};

/** A titled panel of the grid; also a detail page's own panels (S5-01). */
export function Widget({ title, action, children }: Omit<DashboardWidget, 'key'>) {
  const titleId = useId();
  return (
    <section
      aria-labelledby={titleId}
      className='flex min-w-0 flex-col gap-4 rounded-2xl bg-bg-white-0 p-4 shadow-regular-xs ring-1 ring-stroke-soft-200 ring-inset sm:p-5'
    >
      <div className='flex min-h-8 items-center justify-between gap-3'>
        <h2 id={titleId} className='text-label-md text-text-strong-950'>
          {title}
        </h2>
        {action}
      </div>
      {children}
    </section>
  );
}

export function DashboardPage({ header, filters, strip, widgets }: DashboardPageProps) {
  return (
    <div className={pageColumn}>
      <div data-region='header'>{header}</div>
      {filters && (
        <div data-region='filters' className='flex flex-wrap items-end gap-3'>
          {filters}
        </div>
      )}
      {strip && <div data-region='strip'>{strip}</div>}
      <div data-region='widgets' className='grid gap-4 lg:grid-cols-2'>
        {widgets.map(({ key, ...widget }) => (
          <Widget key={key} {...widget} />
        ))}
      </div>
    </div>
  );
}

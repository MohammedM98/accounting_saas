import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeAll, describe, expect, it, vi } from 'vitest';
import { Providers } from '@/app/providers';
import { ReportFoundation } from '@/app/dev/foundations/Report';
import { DashboardPage } from './dashboard-page';
import { ListPage } from './list-page';
import { ReportPage } from './report-page';
import { StatsStrip, StatsStripSkeleton, type StatFigure } from './stats-strip';

// jsdom has no pointer capture and no scrolling into view; Radix Select calls both.
beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});

function renderAt(ui: ReactNode) {
  const router = createMemoryRouter([{ path: '*', element: ui }]);
  return render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
}

const withProviders = (ui: ReactNode) => <Providers>{ui}</Providers>;

const regions = (root: HTMLElement) => [...root.querySelectorAll<HTMLElement>('[data-region]')].map((el) => el.dataset.region);

// As the API gives them (screens S3, 1.1): already formatted strings, a comparison or a note.
const figures: StatFigure[] = [
  { key: 'count', label: 'عدد الفواتير', value: '128', comparison: { change: '+12.5%', tone: 'good' } },
  { key: 'invoiced', label: 'إجمالي المفوتر', value: '184,250.00', unit: 'شيكل', comparison: { change: '-3.1%', tone: 'bad' } },
  { key: 'collected', label: 'المحصَّل', value: '0.00', unit: 'شيكل', comparison: { change: null, tone: 'neutral' } },
  { key: 'overdue', label: 'المتأخر', value: '-1,030.25', unit: 'شيكل', note: 'حتى اليوم' },
];

describe('the page foundations', () => {
  it('the list page shows its regions in order', () => {
    const { container, rerender } = render(
      withProviders(
      <ListPage
        header={<h1>فواتير المبيعات</h1>}
        toolbar={<button type='button'>تصفية</button>}
        strip={<p>الإحصاءات</p>}
        table={<table aria-label='الفواتير' />}
        bulk={<p>محددة</p>}
        pager={<p>الصفحات</p>}
      />),
    );
    expect(regions(container)).toEqual(['header', 'toolbar', 'strip', 'table', 'bulk', 'pager']);
    // The page heading leads, and the table stays inside its own region.
    expect(within(container.querySelector<HTMLElement>('[data-region="table"]')!).getByRole('table')).toBeInTheDocument();

    // "عرض الإحصاءات" off and nothing ticked: the strip and the bulk bar leave no empty region behind.
    rerender(withProviders(<ListPage header={<h1>فواتير المبيعات</h1>} toolbar={<span />} table={<table />} pager={<p>الصفحات</p>} />));
    expect(regions(container)).toEqual(['header', 'toolbar', 'table', 'pager']);
  });

  it('the report page has no checkbox column and has a totals row', () => {
    // The foundation has no bulk bar to give: a report takes no selection.
    const { container } = render(
      withProviders(<ReportPage header={<h1>دفتر الأستاذ</h1>} filters={<span />} onApply={() => {}} strip={<p />} table={<table />} pager={<p />} />),
    );
    expect(regions(container)).toEqual(['header', 'filters', 'strip', 'table', 'pager']);
    expect(container.querySelector('[data-region="bulk"]')).toBeNull();

    // The report page every report copies, with its placeholder ledger.
    const { container: page } = renderAt(<ReportFoundation />);
    const table = screen.getByRole('table', { name: 'دفتر الأستاذ' });
    expect(within(table).queryByRole('checkbox')).toBeNull();
    // The API's totals row, in the table's footer, under the ledger's double rule.
    const totals = within(table).getAllByRole('rowgroup').at(-1)!;
    expect(totals.tagName).toBe('TFOOT');
    expect(within(totals).getByRole('row')).toHaveTextContent('المجموع');
    expect(page.querySelector('[data-region="bulk"]')).toBeNull();
  });

  it('the report bar applies only on "عرض", in the bar and in the phone sheet', async () => {
    const onApply = vi.fn();
    render(withProviders(<ReportPage header={<h1>دفتر الأستاذ</h1>} filters={<input aria-label='الحساب' />} onApply={onApply} table={<table />} />));
    // One copy of the fields at a time.
    fireEvent.change(screen.getByLabelText('الحساب'), { target: { value: '1101' } });
    expect(onApply).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: 'عرض' }));
    expect(onApply).toHaveBeenCalledTimes(1);

    // The phone's "تصفية" opens the same fields as a sheet; "عرض" at its bottom applies and closes it.
    fireEvent.click(screen.getByRole('button', { name: 'تصفية' }));
    const sheet = await screen.findByRole('dialog', { name: 'تصفية' });
    expect(screen.getAllByLabelText('الحساب')).toHaveLength(1);
    fireEvent.click(within(sheet).getByRole('button', { name: 'عرض' }));
    expect(onApply).toHaveBeenCalledTimes(2);
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  });

  it('the statistics strip shows four figures as given', () => {
    render(
      <Providers>
        <StatsStrip label='إحصاءات فواتير المبيعات' figures={figures} />
      </Providers>,
    );
    const strip = screen.getByRole('group', { name: 'إحصاءات فواتير المبيعات' });
    const terms = within(strip).getAllByRole('term');
    expect(terms.map((term) => term.textContent)).toEqual(['عدد الفواتير', 'إجمالي المفوتر', 'المحصَّل', 'المتأخر']);
    // Each figure exactly as given, left to right inside the Arabic text: a negative and a zero too.
    for (const value of ['128', '184,250.00', '0.00', '-1,030.25']) {
      const figure = within(strip).getByText(value);
      expect(figure).toHaveAttribute('dir', 'ltr');
    }
    // The comparison names its period and isolates the signed change.
    const change = within(strip).getByText('+12.5%');
    expect(change.tagName).toBe('BDI');
    expect(change).toHaveAttribute('dir', 'ltr');
    expect(within(strip).getAllByText('عن الفترة السابقة')).toHaveLength(3);
    // A change with no previous figure is a dash; a figure "as of today" has its note instead.
    expect(within(strip).getByText('—')).toBeInTheDocument();
    expect(within(strip).getByText('حتى اليوم')).toBeInTheDocument();
    expect(within(strip).getAllByText('شيكل')).toHaveLength(3);
  });

  it('the statistics strip refuses a fifth figure and has its skeleton', () => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    const fifth = { key: 'fifth', label: 'خامس', value: '1' };
    expect(() => render(withProviders(<StatsStrip label='إحصاءات' figures={[...figures, fifth]} />))).toThrow(/at most four/);
    vi.restoreAllMocks();

    render(
      <Providers>
        <StatsStripSkeleton count={4} />
      </Providers>,
    );
    expect(screen.getByTestId('stats-strip-skeleton')).toHaveAttribute('aria-busy', 'true');
  });

  it('the dashboard page lays its widgets in a grid, in the order given', () => {
    const { container } = render(
      withProviders(<DashboardPage
        header={<h1>لوحة التحكم</h1>}
        filters={<span />}
        strip={<p />}
        widgets={[
          { key: 'revenue', title: 'الإيرادات والمصروفات', children: <p>أعمدة</p> },
          { key: 'cash', title: 'رصيد النقد والبنوك', children: <p>خط</p> },
        ]}
      />),
    );
    expect(regions(container)).toEqual(['header', 'filters', 'strip', 'widgets']);
    const widgets = within(container.querySelector<HTMLElement>('[data-region="widgets"]')!).getAllByRole('region');
    expect(widgets).toHaveLength(2);
    expect(within(widgets[0]!).getByRole('heading', { name: 'الإيرادات والمصروفات' })).toBeInTheDocument();
    expect(within(widgets[1]!).getByRole('heading', { name: 'رصيد النقد والبنوك' })).toBeInTheDocument();
  });
});

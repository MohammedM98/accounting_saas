import { fireEvent, render, screen, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { meHandler } from '@/test/mocks/handlers';
import { meAnswers } from '@/test/mocks/me';
import { server } from '@/test/setup';
import { PrintLayout } from './print-layout';
import { TotalsPanel, type TotalsRow } from './totals-panel';

// PK-00-P4-19: TotalsPanel and PrintLayout (ui-prompts UI-4). The panel shows what the API gives and
// decides nothing from an amount; the print frame takes the company header from `GET /api/v1/me` (decision 45).

const ILS = { code: 'ILS', decimal_places: 2 };
const JOD = { code: 'JOD', decimal_places: 3 };

const entry = (difference: string): TotalsRow[] => [
  { label: 'مجموع المدين', amount: '2500.0000', currency: ILS, emphasis: 'total' },
  { label: 'مجموع الدائن', amount: '2400.0000', currency: ILS, emphasis: 'total' },
  { label: 'الفرق', amount: difference, currency: ILS, emphasis: 'difference' },
];

const row = (label: string) => screen.getByText(label).closest('[data-row]') as HTMLElement;

describe('TotalsPanel', () => {
  it('shows the totals as given', () => {
    render(
      <TotalsPanel
        caption='مجاميع الفاتورة'
        rows={[
          { label: 'المجموع قبل الضريبة', amount: '1450.0000', currency: ILS },
          { label: 'الخصم', amount: null, currency: ILS },
          { label: 'الضريبة', amount: '232.0000', currency: ILS },
          // Not the sum of the rows above: the panel shows the API's figure, it never adds one.
          { label: 'الإجمالي', amount: '1700.5000', currency: ILS, emphasis: 'total' },
        ]}
      />,
      { wrapper: Providers },
    );
    const panel = screen.getByRole('group', { name: 'مجاميع الفاتورة' });
    expect(within(row('المجموع قبل الضريبة')).getByText('1,450.00')).toHaveAttribute('dir', 'ltr');
    expect(within(row('الخصم')).getByText('—')).toBeInTheDocument();
    expect(within(row('الإجمالي')).getByText('1,700.50')).toHaveClass('num');
    // The currency is named once, over the amounts.
    expect(within(panel).getAllByText('ILS')).toHaveLength(1);
    // The total sits under the ledger's double rule.
    expect(row('الإجمالي')).toHaveClass('border-double');
    // Changes are announced politely.
    expect(panel.closest('[aria-live]')).toHaveAttribute('aria-live', 'polite');
  });

  it('names the currency beside each amount when the rows differ', () => {
    render(
      <TotalsPanel
        caption='المجاميع'
        rows={[
          { label: 'بالدينار', amount: '7.2500', currency: JOD },
          { label: 'بالشيكل', amount: '35.1000', currency: ILS },
        ]}
      />,
      { wrapper: Providers },
    );
    expect(within(row('بالدينار')).getByText('7.250')).toBeInTheDocument();
    expect(within(row('بالدينار')).getByText('JOD')).toBeInTheDocument();
    expect(within(row('بالشيكل')).getByText('ILS')).toBeInTheDocument();
  });

  it('marks a difference with its word', () => {
    const { rerender } = render(<TotalsPanel caption='مجاميع القيد' rows={entry('100.0000')} balanced={false} />, { wrapper: Providers });
    const difference = row('الفرق');
    expect(within(difference).getByText('غير متوازن')).toBeInTheDocument();
    expect(within(difference).getByText('100.00')).toHaveClass('text-error-base');

    // The flag decides, never the amount: balanced shows quietly whatever the figure.
    rerender(<TotalsPanel caption='مجاميع القيد' rows={entry('5.0000')} balanced />);
    expect(screen.queryByText('غير متوازن')).not.toBeInTheDocument();
    expect(within(row('الفرق')).getByText('متوازن')).toBeInTheDocument();
    expect(within(row('الفرق')).getByText('5.00')).not.toHaveClass('text-error-base');

    rerender(<TotalsPanel caption='مجاميع القيد' rows={entry('0.0000')} balanced={false} />);
    expect(within(row('الفرق')).getByText('غير متوازن')).toBeInTheDocument();
  });
});

describe('PrintLayout', () => {
  it('prints the company header from /me, the title, the number and the footer', async () => {
    render(
      <PrintLayout title='قيد يومية' number='JE-2026-00042' status={<span>مرحَّل</span>} footer={<p>أعدّه</p>}>
        <p>جسم المستند</p>
      </PrintLayout>,
      { wrapper: Providers },
    );
    expect(await screen.findByText('شركة النور للتجارة م.خ.م')).toBeInTheDocument();
    expect(screen.getByText('562871234')).toHaveAttribute('dir', 'ltr');
    expect(screen.getByText('info@alnoor.ps')).toBeInTheDocument();
    expect(screen.getByRole('heading', { level: 1, name: /قيد يومية/ })).toBeInTheDocument();
    expect(screen.getByText('JE-2026-00042')).toHaveAttribute('dir', 'ltr');
    expect(screen.getByText('مرحَّل')).toBeInTheDocument();
    expect(screen.getByText('جسم المستند')).toBeInTheDocument();
    expect(screen.getByText('أعدّه')).toBeInTheDocument();
    expect(screen.getByRole('img', { name: /شعار/ })).toHaveAttribute('src', '/api/v1/settings/logo');
    expect(document.querySelector('[data-print-sheet]')).toHaveAttribute('dir', 'rtl');
  });

  it("a data-entry user prints the seller's tax number from /me", async () => {
    const asked: string[] = [];
    server.use(meHandler('data_entry'), http.get('*/api/v1/settings', () => {
      asked.push('settings');
      return HttpResponse.json({ code: 'forbidden', message: '' }, { status: 403 });
    }));
    render(
      <PrintLayout title='فاتورة ضريبية' number='SI-2026-00001'>
        <p>جسم المستند</p>
      </PrintLayout>,
      { wrapper: Providers },
    );
    expect(await screen.findByText('562871234')).toHaveAttribute('dir', 'ltr');
    expect(screen.getByText('شركة النور للتجارة م.خ.م')).toBeInTheDocument();
    expect(screen.getByText('رام الله، شارع الإرسال، عمارة الريان، الطابق الثالث')).toBeInTheDocument();
    expect(screen.getByRole('img', { name: /شعار/ })).toHaveAttribute('src', '/api/v1/settings/logo');
    // Decision 45: the header is /me's, never the settings', which answer 403 to this role.
    expect(asked).toEqual([]);
  });

  it('asks for no logo when /me says there is none, and drops one that does not load', async () => {
    const { data } = meAnswers.viewer;
    server.use(http.get('*/api/v1/me', () => HttpResponse.json({ data: { ...data, company_header: { ...data.company_header!, has_logo: false } } })));
    const { unmount } = render(
      <PrintLayout title='قيد يومية' number='JE-2026-00042'>
        <p>جسم المستند</p>
      </PrintLayout>,
      { wrapper: Providers },
    );
    expect(await screen.findByText('562871234')).toBeInTheDocument();
    expect(screen.queryByRole('img')).not.toBeInTheDocument();
    unmount();

    server.use(meHandler('viewer'));
    render(
      <PrintLayout title='قيد يومية' number='JE-2026-00042'>
        <p>جسم المستند</p>
      </PrintLayout>,
      { wrapper: Providers },
    );
    // A file lost from the disk answers 404; the browser then fires `error`.
    fireEvent.error(await screen.findByRole('img', { name: /شعار/ }));
    expect(screen.queryByRole('img')).not.toBeInTheDocument();
  });
});

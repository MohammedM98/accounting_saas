import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import type { ReactNode } from 'react';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { range } from '@/test/range';
import { Providers } from '@/app/providers';
import type { Money } from '@/lib/money';
import { server } from '@/test/setup';
import type { BulkAction } from './bulk-bar';
import type { Column } from './columns';
import { DataTable } from './data-table';

// PK-00-P4-16: DataTable part 2: the checkbox column and the bulk bar, row actions, the totals
// row from the API and the choice of columns (ui-prompts UI-4, screens S3 section 1.1).

// jsdom has no pointer capture and no scrolling into view; Radix Dropdown calls both.
beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});
afterEach(() => localStorage.clear());

type Invoice = { id: number; number: string; partner: { name: string }; total: Money; status: 'draft' | 'approved' };

const invoices: Invoice[] = Array.from({ length: 30 }, (_, i) => ({
  id: i + 1,
  number: `SI-2026-${String(i + 1).padStart(5, '0')}`,
  partner: { name: `عميل ${i + 1}` },
  total: '100.0000',
  status: i < 2 ? 'draft' : 'approved',
}));

const columns: Column<Invoice>[] = [
  { key: 'number', header: 'dev.components.table.columns.number', type: 'code' },
  { key: 'partner.name', header: 'dev.components.table.columns.customer', type: 'text' },
  { key: 'total', header: 'dev.components.table.columns.total', type: 'money' },
  { key: 'status', header: 'dev.components.table.columns.status', type: 'status', status: 'invoice' },
];

function answer(url: URL, extra: Record<string, unknown> = {}) {
  const n = Number(url.searchParams.get('page') ?? '1');
  const per = Number(url.searchParams.get('per_page') ?? '25');
  return HttpResponse.json({ data: invoices.slice((n - 1) * per, n * per), meta: { page: n, per_page: per, total: invoices.length, ...extra } });
}

function renderIn(ui: ReactNode) {
  const router = createMemoryRouter([
    { path: '/invoices/:id', element: <p>فُتح المستند</p> },
    { path: '*', element: ui },
  ]);
  return render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
}

const source = { queryKey: ['invoices', 'selection'], endpoint: '/api/v1/invoices' };
const empty = { text: 'dev.components.table.empty' };
const bar = () => screen.queryByRole('toolbar', { name: 'إجراءات على الصفوف المحددة' });
const inTable = () => within(screen.getByRole('table'));
const tick = (number: string) => fireEvent.click(inTable().getByRole('checkbox', { name: `تحديد ${number}` }));

describe('DataTable selection and bulk bar', () => {
  it('the bulk bar shows the count and the passed actions only', async () => {
    server.use(http.get('*/api/v1/invoices', ({ request }) => answer(new URL(request.url))));
    const print = vi.fn(async () => undefined);
    const exportRows = vi.fn(async () => undefined);
    const actions: BulkAction<Invoice>[] = [
      { key: 'print', run: print },
      { key: 'export', run: exportRows },
    ];
    renderIn(<DataTable caption='dev.components.table.caption' columns={columns} source={source} bulkActions={actions} empty={empty} />);
    await screen.findByText(range('1–25', '30'));

    // Nothing ticked: no bar.
    expect(bar()).toBeNull();
    tick('SI-2026-00001');
    tick('SI-2026-00002');

    const toolbar = bar()!;
    expect(toolbar).toHaveTextContent('2 محددة');
    // The two actions the screen passed, and "إلغاء التحديد"; never one it did not pass.
    expect(within(toolbar).getAllByRole('button').map((b) => b.textContent || b.getAttribute('aria-label'))).toEqual(['طباعة', 'تصدير', 'إلغاء التحديد']);
    expect(within(toolbar).queryByRole('button', { name: /حذف/ })).toBeNull();
    // The ticked row is marked as selected.
    expect(inTable().getByRole('checkbox', { name: 'تحديد SI-2026-00001' }).closest('tr')).toHaveAttribute('data-selected', 'true');

    fireEvent.click(within(toolbar).getByRole('button', { name: 'طباعة' }));
    await waitFor(() => expect(print).toHaveBeenCalledWith([1, 2], [invoices[0], invoices[1]]));

    // The header box ticks the whole page, and only the page.
    fireEvent.click(screen.getByRole('checkbox', { name: 'تحديد صفوف الصفحة' }));
    expect(bar()).toHaveTextContent('25 محددة');

    // "إلغاء التحديد" clears and the bar leaves.
    fireEvent.click(within(bar()!).getByRole('button', { name: 'إلغاء التحديد' }));
    expect(bar()).toBeNull();

    // Ticking is kept for the current page only.
    tick('SI-2026-00003');
    fireEvent.click(screen.getByRole('button', { name: 'الصفحة التالية' }));
    await screen.findByText(range('26–30', '30'));
    expect(bar()).toBeNull();
  });

  it('no bulk actions, no checkbox column', async () => {
    server.use(http.get('*/api/v1/invoices', ({ request }) => answer(new URL(request.url))));
    renderIn(<DataTable caption='dev.components.table.caption' columns={columns} source={source} empty={empty} />);
    await screen.findByText(range('1–25', '30'));
    expect(screen.queryAllByRole('checkbox')).toHaveLength(0);
  });

  it('delete drafts is enabled for drafts only, asks once, and names the row that failed', async () => {
    let asked = 0;
    server.use(http.get('*/api/v1/invoices', ({ request }) => ((asked += 1), answer(new URL(request.url)))));
    const run = vi.fn(async (ids: (number | string)[]) => ({ failed: [{ id: ids[1]!, message: 'لم تعد مسودة' }] }));
    const actions: BulkAction<Invoice>[] = [{ key: 'deleteDrafts', enabled: (rows) => rows.every((row) => row.status === 'draft'), run }];
    renderIn(<DataTable caption='dev.components.table.caption' columns={columns} source={source} bulkActions={actions} empty={empty} />);
    await screen.findByText(range('1–25', '30'));

    // A ticked approved invoice disables it.
    tick('SI-2026-00001');
    tick('SI-2026-00003');
    expect(within(bar()!).getByRole('button', { name: 'حذف المسودات' })).toBeDisabled();
    tick('SI-2026-00003');
    tick('SI-2026-00002');
    fireEvent.click(within(bar()!).getByRole('button', { name: 'حذف المسودات' }));

    // One ConfirmDialog for all the ticked rows.
    const dialog = await screen.findByRole('alertdialog');
    expect(dialog).toHaveTextContent('2');
    fireEvent.click(within(dialog).getByRole('button', { name: 'حذف المسودات' }));
    await waitFor(() => expect(run).toHaveBeenCalledWith([1, 2], [invoices[0], invoices[1]]));

    // The bar says how many were done and names the one that failed with its message; the list reloads.
    const report = await within(bar()!).findByRole('status');
    expect(report).toHaveTextContent('تمّ 1، وتعذّر 1');
    expect(report).toHaveTextContent('SI-2026-00002: لم تعد مسودة');
    await waitFor(() => expect(asked).toBeGreaterThan(1));
  });
});

describe('DataTable row actions, totals and columns', () => {
  it('the totals row shows the API figures as given', async () => {
    // The page's rows add up to 2,500.00; the API's figure is for the whole filter, and it is the one shown.
    server.use(http.get('*/api/v1/invoices', ({ request }) => answer(new URL(request.url), { totals: { total: '126480.5000' } })));
    renderIn(<DataTable caption='dev.components.table.caption' columns={columns} source={source} totals empty={empty} />);
    await screen.findByText(range('1–25', '30'));

    const foot = screen.getByRole('table').querySelector('tfoot')!;
    expect(foot).not.toBeNull();
    const row = within(foot).getByRole('row');
    // The ledger's double rule above it (the signature line of ui-references).
    expect(row.className).toMatch(/border-double/);
    expect(within(row).getAllByRole('cell').map((cell) => cell.textContent)).toEqual(['المجموع', '', '126,480.50', '']);
    expect(foot).not.toHaveTextContent('2,500.00');
    // The figure is flush right in dir="ltr", like the amounts above it.
    expect(within(row).getByText('126,480.50').closest('[dir="ltr"]')).toHaveClass('num');
  });

  it('a row menu holds the actions the screen gives for that row, and opening it does not open the row', async () => {
    server.use(http.get('*/api/v1/invoices', ({ request }) => answer(new URL(request.url))));
    const onSelect = vi.fn();
    const rowHref = (row: Invoice) => `/invoices/${row.id}`;
    const withActions: Column<Invoice>[] = [
      ...columns,
      {
        key: 'actions',
        header: 'table.rowActions',
        type: 'actions',
        actions: (row) => (row.status === 'draft' ? [{ key: 'delete', label: 'dev.components.table.rowDelete', tone: 'error', onSelect }] : []),
      },
    ];
    renderIn(<DataTable caption='dev.components.table.caption' columns={withActions} source={source} rowHref={rowHref} empty={empty} />);
    await screen.findByText(range('1–25', '30'));

    // A row with no action has no menu.
    expect(inTable().queryByRole('button', { name: 'إجراءات SI-2026-00003' })).toBeNull();
    const trigger = inTable().getByRole('button', { name: 'إجراءات SI-2026-00001' });
    fireEvent.keyDown(trigger, { key: 'Enter' });
    fireEvent.click(await screen.findByRole('menuitem', { name: 'حذف' }));
    expect(onSelect).toHaveBeenCalledWith(invoices[0]);
    expect(screen.getByText(range('1–25', '30'))).toBeInTheDocument();
    expect(screen.queryByText('فُتح المستند')).toBeNull();
  });

  it('the columns menu hides a column and keeps the choice for the user', async () => {
    server.use(http.get('*/api/v1/invoices', ({ request }) => answer(new URL(request.url))));
    const ui = <DataTable caption='dev.components.table.caption' columns={columns} source={source} empty={empty} />;
    const view = renderIn(ui);
    await screen.findByText(range('1–25', '30'));
    expect(screen.getByRole('columnheader', { name: 'العميل' })).toBeInTheDocument();

    fireEvent.keyDown(screen.getByRole('button', { name: 'الأعمدة' }), { key: 'Enter' });
    // The first column names the row and stays.
    expect(await screen.findByRole('menuitemcheckbox', { name: 'رقم الفاتورة' })).toHaveAttribute('aria-disabled', 'true');
    fireEvent.click(screen.getByRole('menuitemcheckbox', { name: 'العميل' }));
    await waitFor(() => expect(screen.queryByRole('columnheader', { name: 'العميل' })).toBeNull());
    view.unmount();

    renderIn(ui);
    await screen.findByText(range('1–25', '30'));
    expect(screen.queryByRole('columnheader', { name: 'العميل' })).toBeNull();
    expect(screen.getByRole('columnheader', { name: 'رقم الفاتورة' })).toBeInTheDocument();
  });

  it('hiding the sorted column goes back to the list\'s own sort', async () => {
    const asked: string[] = [];
    server.use(http.get('*/api/v1/invoices', ({ request }) => (asked.push(new URL(request.url).search), answer(new URL(request.url)))));
    const sortable = columns.map((c) => ({ ...c, sortable: true }));
    renderIn(<DataTable caption='dev.components.table.caption' columns={sortable} defaultSort='number' source={{ ...source, queryKey: ['invoices', 'hide-sorted'] }} empty={empty} />);
    await screen.findByText(range('1–25', '30'));
    fireEvent.click(screen.getByRole('button', { name: /العميل/ }));
    await waitFor(() => expect(asked.at(-1)).toContain('sort=partner.name'));
    fireEvent.keyDown(screen.getByRole('button', { name: 'الأعمدة' }), { key: 'Enter' });
    fireEvent.click(await screen.findByRole('menuitemcheckbox', { name: 'العميل' }));
    await waitFor(() => expect(asked.at(-1)).toContain('sort=number'));
  });

  it('columns fold below their width until the user ticks one, and the choice then wins over the width', async () => {
    let width = 1280;
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: width >= Number(/min-width: (\d+)px/.exec(query)?.[1] ?? 0), media: query, addEventListener() {}, removeEventListener() {} }));
    try {
      server.use(http.get('*/api/v1/invoices', ({ request }) => answer(new URL(request.url))));
      const folding = columns.map((column) => ({ ...column, ...(column.key === 'partner.name' && { from: 1440 }), ...(column.key === 'status' && { from: 1800 }) }));
      renderIn(<DataTable caption='dev.components.table.caption' columns={folding} source={{ ...source, queryKey: ['invoices', 'fold'] }} empty={empty} />);
      await screen.findByText(range('1–25', '30'));
      const headers = () => screen.getAllByRole('columnheader').map((cell) => cell.textContent);
      expect(headers()).toEqual(['رقم الفاتورة', 'الإجمالي (ILS)']);
      // A wider window brings them back, each at its own width.
      width = 1500;
      act(() => void window.dispatchEvent(new Event('resize')));
      expect(headers()).toEqual(['رقم الفاتورة', 'العميل', 'الإجمالي (ILS)']);
      fireEvent.keyDown(screen.getByRole('button', { name: 'الأعمدة' }), { key: 'Enter' });
      fireEvent.click(await screen.findByRole('menuitemcheckbox', { name: 'الحالة' }));
      // The menu stays open for another choice, and hides the page while it does.
      fireEvent.keyDown(screen.getByRole('menu'), { key: 'Escape' });
      await waitFor(() => expect(headers()).toEqual(['رقم الفاتورة', 'العميل', 'الإجمالي (ILS)', 'الحالة']));
      width = 1280;
      act(() => void window.dispatchEvent(new Event('resize')));
      expect(headers()).toEqual(['رقم الفاتورة', 'العميل', 'الإجمالي (ILS)', 'الحالة']);
    } finally {
      vi.unstubAllGlobals();
    }
  });

  it('the column the list is sorted by does not fold', async () => {
    let width = 1500;
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: width >= Number(/min-width: (\d+)px/.exec(query)?.[1] ?? 0), media: query, addEventListener() {}, removeEventListener() {} }));
    try {
      server.use(http.get('*/api/v1/invoices', ({ request }) => answer(new URL(request.url))));
      const folding = columns.map((column) => ({ ...column, ...(column.key === 'partner.name' && { from: 1440, sortable: true }) }));
      renderIn(<DataTable caption='dev.components.table.caption' columns={folding} source={{ ...source, queryKey: ['invoices', 'fold-sorted'] }} empty={empty} />);
      await screen.findByText(range('1–25', '30'));
      fireEvent.click(screen.getByRole('button', { name: /العميل/ }));
      width = 1280;
      act(() => void window.dispatchEvent(new Event('resize')));
      expect(screen.getByRole('columnheader', { name: /العميل/ })).toBeInTheDocument();
    } finally {
      vi.unstubAllGlobals();
    }
  });
});

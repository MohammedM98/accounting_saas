import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { delay, http, HttpResponse } from 'msw';
import type { ReactNode } from 'react';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { describe, expect, it } from 'vitest';
import { range } from '@/test/range';
import { Providers } from '@/app/providers';
import componentsSource from '@/app/dev/Components.tsx?raw';
import { DataTableExample } from '@/app/dev/Components';
import type { Money } from '@/lib/money';
import { server } from '@/test/setup';
import type { Column } from './columns';
import { DataTable } from './data-table';

// PK-00-P4-15: DataTable part 1, columns, server data and states (ui-prompts UI-4, conventions C4 and C6).

type User = { id: number; name: string; email: string; role: { name_ar: string }; is_active: boolean; last_login_at: string | null };

const users: User[] = Array.from({ length: 30 }, (_, i) => ({
  id: i + 1,
  name: `مستخدم ${String(i + 1).padStart(2, '0')}`,
  email: `user${i + 1}@example.test`,
  role: { name_ar: 'محاسب' },
  is_active: true,
  last_login_at: null,
}));

const userColumns: Column<User>[] = [
  { key: 'name', header: 'dev.components.table.columns.name', type: 'text', sortable: true },
  { key: 'email', header: 'dev.components.table.columns.email', type: 'code', sortable: true },
  { key: 'role.name_ar', header: 'dev.components.table.columns.role', type: 'text' },
];

/** The list answer of C4 for the asked page, as the API pages it. */
function page<Row>(rows: Row[], url: URL) {
  const n = Number(url.searchParams.get('page') ?? '1');
  const per = Number(url.searchParams.get('per_page') ?? '25');
  return HttpResponse.json({ data: rows.slice((n - 1) * per, n * per), meta: { page: n, per_page: per, total: rows.length } });
}

function renderIn(ui: ReactNode) {
  const router = createMemoryRouter([{ path: '*', element: ui }]);
  return render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
}

const table = () => screen.getByRole('table');
const bodyRows = () => within(table()).getAllByRole('row').filter((row) => row.closest('tbody'));

describe('DataTable', () => {
  it('sends page=1&per_page=25&sort=name and shows 1–25 من 30', async () => {
    const asked: string[] = [];
    server.use(
      http.get('*/api/v1/users', ({ request }) => {
        const url = new URL(request.url);
        asked.push(url.search);
        return page(users, url);
      }),
    );
    renderIn(
      <DataTable caption='dev.components.table.usersCaption' columns={userColumns} defaultSort='name' source={{ queryKey: ['users'], endpoint: '/api/v1/users' }} empty={{ text: 'dev.components.table.empty' }} />,
    );

    expect(await screen.findByText(range('1–25', '30'))).toBeInTheDocument();
    expect(asked).toEqual(['?page=1&per_page=25&sort=name']);
    expect(bodyRows()).toHaveLength(25);
    // A nested key reads the nested field; the default sort is marked on its header.
    expect(within(bodyRows()[0]!).getByText('محاسب')).toBeInTheDocument();
    expect(screen.getByRole('columnheader', { name: /الاسم/ })).toHaveAttribute('aria-sort', 'ascending');

    // The next page asks the server for page 2; the server, not the browser, holds the rows.
    fireEvent.click(screen.getByRole('button', { name: 'الصفحة التالية' }));
    expect(await screen.findByText(range('26–30', '30'))).toBeInTheDocument();
    expect(asked.at(-1)).toBe('?page=2&per_page=25&sort=name');
    await waitFor(() => expect(bodyRows()).toHaveLength(5));

    // A second click on the sorted header sends the descending sort and goes back to page 1.
    fireEvent.click(screen.getByRole('button', { name: /الاسم/ }));
    await waitFor(() => expect(asked.at(-1)).toBe('?page=1&per_page=25&sort=-name'));
    expect(await screen.findByText(range('1–25', '30'))).toBeInTheDocument();
    expect(screen.getByRole('columnheader', { name: /الاسم/ })).toHaveAttribute('aria-sort', 'descending');

    // A column that is not sortable has no sort button.
    expect(within(screen.getByRole('columnheader', { name: 'الدور' })).queryByRole('button')).toBeNull();
  });

  it('aligns money flush right with decimal points in one column', async () => {
    type Invoice = { id: number; number: string; total: Money; paid: Money; currency: { code: string; decimal_places: number } };
    const rows: Invoice[] = [
      { id: 1, number: 'SI-2026-00039', total: '126480.0000', paid: '7.2500', currency: { code: 'JOD', decimal_places: 3 } },
      { id: 2, number: 'SI-2026-00040', total: '14.5000', paid: '-30.2500', currency: { code: 'JOD', decimal_places: 3 } },
      { id: 3, number: 'SI-2026-00041', total: '962.7500', paid: '0.0000', currency: { code: 'JOD', decimal_places: 3 } },
    ];
    server.use(http.get('*/api/v1/invoices', ({ request }) => page(rows, new URL(request.url))));
    const columns: Column<Invoice>[] = [
      { key: 'number', header: 'dev.components.table.columns.number', type: 'code' },
      // No currency given: the base currency, named in the header all the same.
      { key: 'total', header: 'dev.components.table.columns.total', type: 'money' },
      { key: 'paid', header: 'dev.components.table.columns.paid', type: 'money', currency: (row) => row.currency },
    ];
    renderIn(<DataTable caption='dev.components.table.caption' columns={columns} source={{ queryKey: ['invoices'], endpoint: '/api/v1/invoices' }} empty={{ text: 'dev.components.table.empty' }} />);
    await within(await screen.findByRole('table')).findByText('126,480.00');

    const header = screen.getByRole('columnheader', { name: /الإجمالي/ });
    // The currency is named once, in the header (the base currency of /me), and not in the cells.
    await waitFor(() => expect(header).toHaveTextContent('ILS'));
    const index = [...header.parentElement!.children].indexOf(header);
    const cells = bodyRows().map((row) => row.children[index] as HTMLElement);
    expect(cells.map((cell) => cell.textContent)).toEqual(['126,480.00', '14.50', '962.75']);

    // Flush right: in a right-to-left table that is the start edge, the header's edge too; never
    // the end. The figure itself reads left to right with tabular digits, so the points line up.
    for (const cell of [header, ...cells]) {
      expect(cell).toHaveClass('text-start');
      expect(cell.className).not.toMatch(/text-(end|center)/);
    }
    for (const cell of cells) {
      const figure = cell.querySelector('[dir="ltr"]');
      expect(figure).not.toBeNull();
      expect(figure).toHaveClass('num');
    }

    // A currency per row: its own decimal places, and its code beside each figure since the
    // header cannot name one; a negative and a zero look like any other amount.
    const paid = bodyRows().map((row) => row.children[index + 1] as HTMLElement);
    expect(paid.map((cell) => cell.textContent)).toEqual(['JOD 7.250', 'JOD -30.250', 'JOD 0.000']);
    expect(paid[0]).toHaveClass('text-start');
  });

  it('shows loading, empty, error and data', async () => {
    let answer: 'data' | 'empty' | 'error' = 'error';
    server.use(
      http.get('*/api/v1/users', async ({ request }) => {
        await delay(50);
        if (answer === 'error') return HttpResponse.json({ message: '' }, { status: 500 });
        return page(answer === 'empty' ? [] : users, new URL(request.url));
      }),
    );
    const view = renderIn(
      <DataTable caption='dev.components.table.usersCaption' columns={userColumns} source={{ queryKey: ['users', 'states'], endpoint: '/api/v1/users' }} empty={{ text: 'dev.components.table.empty' }} />,
    );

    // Loading: the list skeleton, busy.
    expect(screen.getByTestId('state-loading')).toHaveAttribute('data-shape', 'list');

    // Error: the message and a real retry button (a 500 is tried again twice first).
    const retry = await screen.findByRole('button', { name: 'إعادة المحاولة' }, { timeout: 10000 });
    expect(screen.getByRole('alert')).toHaveTextContent('تعذّر تحميل القائمة');
    expect(screen.queryByRole('table')).toBeNull();

    // Data, after the retry.
    answer = 'data';
    fireEvent.click(retry);
    expect(await screen.findByText(range('1–25', '30'))).toBeInTheDocument();
    expect(bodyRows()).toHaveLength(25);
    view.unmount();

    // Empty: the screen's text, no table and no pager.
    answer = 'empty';
    renderIn(
      <DataTable caption='dev.components.table.usersCaption' columns={userColumns} source={{ queryKey: ['users', 'empty'], endpoint: '/api/v1/users' }} empty={{ text: 'dev.components.table.empty' }} />,
    );
    expect(await screen.findByText('لا توجد صفوف بعد')).toBeInTheDocument();
    expect(screen.queryByRole('table')).toBeNull();
    expect(screen.queryByText(/من 0/)).toBeNull();
  });

  it('a later page that fails shows the error, not the old rows', async () => {
    server.use(
      http.get('*/api/v1/users', ({ request }) => {
        const url = new URL(request.url);
        return url.searchParams.get('page') === '2' ? HttpResponse.json({ message: '' }, { status: 404 }) : page(users, url);
      }),
    );
    renderIn(<DataTable caption='dev.components.table.usersCaption' columns={userColumns} source={{ queryKey: ['users', 'later'], endpoint: '/api/v1/users' }} empty={{ text: 'dev.components.table.empty' }} />);
    await screen.findByText(range('1–25', '30'));
    fireEvent.click(screen.getByRole('button', { name: 'الصفحة التالية' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('تعذّر تحميل القائمة');
    expect(screen.queryByRole('table')).toBeNull();
  });

  it('a screen declares a table in under twenty lines', async () => {
    // The example on /dev/components, between its two marks, is the whole of a screen's table.
    const example = /\/\/ example:start\n([\s\S]*?)\/\/ example:end/.exec(componentsSource)?.[1];
    expect(example).toBeDefined();
    expect(example!.trimEnd().split('\n').length).toBeLessThan(20);
    expect(example).not.toMatch(/className|style=/);

    // And it works: the table, its rows from the server, and on a phone one card per row.
    renderIn(<DataTableExample />);
    expect(await within(await screen.findByRole('table')).findAllByRole('row')).not.toHaveLength(0);
    const cards = screen.getByRole('list', { name: 'فواتير المبيعات' });
    expect(within(cards).getAllByRole('listitem')).toHaveLength(bodyRows().length);
    // A card shows the first three columns and the amount.
    const card = within(cards).getAllByRole('listitem')[0]!;
    expect(card).toHaveTextContent('مؤسسة الريان للتجارة');
    expect(card).toHaveTextContent('4,250.00');
  });
});

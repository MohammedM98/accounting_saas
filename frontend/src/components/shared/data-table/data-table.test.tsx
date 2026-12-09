import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { delay, http, HttpResponse } from 'msw';
import { useState, type ReactNode } from 'react';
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

function renderIn(ui: ReactNode, at = '/') {
  const router = createMemoryRouter([{ path: '*', element: ui }], { initialEntries: [at] });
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

  it('a selected row is marked, and Up and Down move the selection with the focus (S2-03 part 7)', async () => {
    server.use(http.get('*/api/v1/users', ({ request }) => page(users.slice(0, 3), new URL(request.url))));
    const opened: number[] = [];
    function Selecting() {
      const [selected, setSelected] = useState<number | null>(null);
      return (
        <DataTable<User>
          caption='dev.components.table.caption'
          columns={userColumns}
          source={{ queryKey: ['users', 'select'], endpoint: '/api/v1/users' }}
          selected={selected}
          onRowOpen={(row) => {
            opened.push(row.id);
            setSelected(row.id);
          }}
          empty={{ text: 'dev.components.table.empty' }}
        />
      );
    }
    renderIn(<Selecting />);
    await within(await screen.findByRole('table')).findByText('مستخدم 01');
    const [first, second] = bodyRows();
    expect(first).toHaveAttribute('aria-selected', 'false');
    fireEvent.click(first!);
    await waitFor(() => expect(bodyRows()[0]).toHaveAttribute('aria-selected', 'true'));
    bodyRows()[0]!.focus();
    fireEvent.keyDown(bodyRows()[0]!, { key: 'ArrowDown' });
    await waitFor(() => expect(bodyRows()[1]).toHaveAttribute('aria-selected', 'true'));
    expect(bodyRows()[1]).toHaveFocus();
    expect(bodyRows()[0]).toHaveAttribute('aria-selected', 'false');
    expect(second).toBeDefined();
    expect(opened).toEqual([1, 2]);
  });

  it('urlFilters given by name sends only those parameters of the address', async () => {
    const asked: URLSearchParams[] = [];
    server.use(
      http.get('*/api/v1/users', ({ request }) => {
        const url = new URL(request.url);
        asked.push(url.searchParams);
        return page(users, url);
      }),
    );
    renderIn(
      <DataTable<User>
        caption='dev.components.table.caption'
        columns={userColumns}
        source={{ queryKey: ['users', 'named'], endpoint: '/api/v1/users' }}
        urlFilters={['filter[is_active]']}
        empty={{ text: 'dev.components.table.empty' }}
      />,
      '/?filter[is_active]=1&filter[date_from]=2026-03-01&search=x',
    );
    await within(await screen.findByRole('table')).findByText('مستخدم 01');
    expect(asked[0]?.get('filter[is_active]')).toBe('1');
    expect(asked[0]?.has('filter[date_from]')).toBe(false);
    expect(asked[0]?.has('search')).toBe(false);
  });

  describe('tree mode', () => {
    // PK-04-P4-01: one level per call (S2-01 part 1, screens S2 point 2), a group's children loaded when it opens.
    type Node = { id: number; parent_id: number | null; code: string; name: string; is_group: boolean };
    const nodes: Node[] = [
      { id: 1, parent_id: null, code: '1', name: 'الأصول', is_group: true },
      { id: 2, parent_id: null, code: '2', name: 'الخصوم', is_group: true },
      { id: 11, parent_id: 1, code: '11', name: 'الأصول المتداولة', is_group: true },
      { id: 12, parent_id: 1, code: '12', name: 'الأصول الثابتة', is_group: false },
      { id: 111, parent_id: 11, code: '1101', name: 'الصندوق', is_group: false },
      // 105 children of the liabilities: more than one call holds.
      ...Array.from({ length: 105 }, (_, i) => ({ id: 1000 + i, parent_id: 2, code: `2${String(i).padStart(3, '0')}`, name: `خصم ${i}`, is_group: false })),
    ];
    const columns: Column<Node>[] = [
      { key: 'code', header: 'dev.components.table.columns.number', type: 'code', sortable: true },
      { key: 'name', header: 'dev.components.table.columns.name', type: 'text' },
    ];

    function serve({ fail = [] as string[], failMore = false } = {}) {
      const asked: string[] = [];
      server.use(
        http.get('*/api/v1/nodes', ({ request }) => {
          const url = new URL(request.url);
          asked.push(decodeURIComponent(url.search));
          const parent = url.searchParams.get('filter[parent_id]');
          if (parent !== null && fail.includes(parent)) return HttpResponse.json({ message: '' }, { status: 404 });
          if (failMore && url.searchParams.get('page') === '2') return HttpResponse.json({ message: '' }, { status: 404 });
          const search = url.searchParams.get('search');
          const rows = search ? nodes.filter((n) => n.name.includes(search)) : nodes.filter((n) => String(n.parent_id) === (parent ?? 'null'));
          return page(rows, url);
        }),
      );
      return asked;
    }
    const tree = (at = '/', reveal?: { open: string[]; mark: string }) =>
      renderIn(
        <DataTable<Node>
          caption='dev.components.table.caption'
          columns={columns}
          defaultSort='code'
          urlFilters
          tree={{ param: 'filter[parent_id]', isGroup: (row) => row.is_group, ...reveal }}
          source={{ queryKey: ['nodes'], endpoint: '/api/v1/nodes' }}
          empty={{ text: 'dev.components.table.empty' }}
        />,
        at,
      );
    const rowNamed = (name: string) => bodyRows().find((row) => within(row).queryByText(name))!;
    // The phone's list holds the same rows: every query here reads the table.
    const inTable = async () => within(await screen.findByRole('table'));

    it('loads the top level only, then a group\'s children when it opens', async () => {
      const asked = serve();
      tree();
      expect(await within(await screen.findByRole('table')).findByText('الأصول')).toBeInTheDocument();
      expect(asked).toEqual(['?page=1&per_page=100&sort=code&filter[parent_id]=null']);
      expect(bodyRows()).toHaveLength(2);
      // A level that fits one call has no pager.
      expect(screen.queryByRole('navigation', { name: 'التنقّل بين الصفحات' })).toBeNull();

      const chevron = within(rowNamed('الأصول')).getByRole('button', { name: 'فتح الأصول' });
      expect(chevron).toHaveAttribute('aria-expanded', 'false');
      // A final row has no chevron.
      fireEvent.click(chevron);
      expect(await (await inTable()).findByText('الأصول المتداولة')).toBeInTheDocument();
      expect(asked.slice(1)).toEqual(['?page=1&per_page=100&sort=code&filter[parent_id]=1']);
      expect(within(rowNamed('الأصول')).getByRole('button', { name: 'إغلاق الأصول' })).toHaveAttribute('aria-expanded', 'true');
      // The children sit under their parent, before its next sibling, one level in.
      expect(bodyRows().map((row) => row.getAttribute('data-depth'))).toEqual(['0', '1', '1', '0']);
      expect(bodyRows().map((row) => within(row).getAllByRole('cell')[1]!.textContent)).toEqual(['الأصول', 'الأصول المتداولة', 'الأصول الثابتة', 'الخصوم']);
      expect(within(rowNamed('الأصول الثابتة')).queryByRole('button', { name: /^فتح/ })).toBeNull();

      // Closing hides the children; opening again shows them from the cache, with no new call.
      fireEvent.click(within(rowNamed('الأصول')).getByRole('button', { name: 'إغلاق الأصول' }));
      await waitFor(() => expect(bodyRows()).toHaveLength(2));
      fireEvent.click(within(rowNamed('الأصول')).getByRole('button', { name: 'فتح الأصول' }));
      expect(await (await inTable()).findByText('الأصول المتداولة')).toBeInTheDocument();
      expect(asked).toHaveLength(2);
    });

    it('a group being opened shows its skeleton, and a failed one its own retry', async () => {
      serve({ fail: ['1'] });
      tree();
      fireEvent.click(await (await inTable()).findByRole('button', { name: 'فتح الأصول' }));
      expect(screen.getByTestId('tree-loading')).toBeInTheDocument();
      const retry = await (await inTable()).findByRole('button', { name: 'إعادة المحاولة' }, { timeout: 10000 });
      // The failure sits under its group; the rest of the tree stays.
      expect(retry.closest('tr')?.previousElementSibling).toBe(rowNamed('الأصول'));
      expect(rowNamed('الخصوم')).toBeDefined();
      serve();
      fireEvent.click(retry);
      expect(await (await inTable()).findByText('الأصول المتداولة')).toBeInTheDocument();
    });

    it('a level of more than 100 shows "عرض المزيد", which asks the next 100', async () => {
      const asked = serve();
      tree();
      fireEvent.click(await (await inTable()).findByRole('button', { name: 'فتح الخصوم' }));
      const inside = await inTable();
      expect(await inside.findByText('خصم 99')).toBeInTheDocument();
      expect(inside.queryByText('خصم 100')).toBeNull();
      fireEvent.click(inside.getByRole('button', { name: 'عرض المزيد' }));
      expect(await inside.findByText('خصم 104')).toBeInTheDocument();
      expect(asked.at(-1)).toBe('?page=2&per_page=100&sort=code&filter[parent_id]=2');
      expect(inside.queryByRole('button', { name: 'عرض المزيد' })).toBeNull();
    });

    it('a failed "عرض المزيد" keeps the rows already shown and says so beside the button', async () => {
      serve({ failMore: true });
      tree();
      fireEvent.click(await (await inTable()).findByRole('button', { name: 'فتح الخصوم' }));
      const inside = await inTable();
      expect(await inside.findByText('خصم 99')).toBeInTheDocument();
      fireEvent.click(inside.getByRole('button', { name: 'عرض المزيد' }));
      expect(await inside.findByRole('alert')).toHaveTextContent('تعذّر تحميل هذا المستوى');
      expect(inside.getByText('خصم 99')).toBeInTheDocument();
      expect(inside.getByText('الأصول')).toBeInTheDocument();
      // The button asks again.
      serve();
      fireEvent.click(inside.getByRole('button', { name: 'عرض المزيد' }));
      expect(await inside.findByText('خصم 104')).toBeInTheDocument();
    });

    it('Left opens a group and Right closes it (S2-01 part 7)', async () => {
      serve();
      tree();
      await (await inTable()).findByText('الأصول');
      const row = rowNamed('الأصول');
      fireEvent.keyDown(row, { key: 'ArrowLeft' });
      expect(await (await inTable()).findByText('الأصول المتداولة')).toBeInTheDocument();
      // Down moves to the first child.
      fireEvent.keyDown(rowNamed('الأصول'), { key: 'ArrowDown' });
      expect(rowNamed('الأصول المتداولة')).toHaveFocus();
      fireEvent.keyDown(rowNamed('الأصول'), { key: 'ArrowRight' });
      await waitFor(() => expect(within(screen.getByRole('table')).queryByText('الأصول المتداولة')).toBeNull());
    });

    it('opens the given groups and marks the given row, which takes the focus (the return from S2-02)', async () => {
      // jsdom does not lay out, so it has no scrollIntoView.
      Element.prototype.scrollIntoView ??= () => {};
      const asked = serve();
      tree('/', { open: ['1', '11'], mark: '111' });
      const row = (await (await inTable()).findByText('الصندوق')).closest('tr')!;
      expect(row).toHaveAttribute('data-marked', 'true');
      await waitFor(() => expect(document.activeElement).toBe(row));
      expect(bodyRows().filter((r) => r.hasAttribute('data-marked'))).toEqual([row]);
      expect(within(rowNamed('الأصول')).getByRole('button', { name: 'إغلاق الأصول' })).toHaveAttribute('aria-expanded', 'true');
      expect(asked).toEqual(['?page=1&per_page=100&sort=code&filter[parent_id]=null', '?page=1&per_page=100&sort=code&filter[parent_id]=1', '?page=1&per_page=100&sort=code&filter[parent_id]=11']);
      // The groups stay the user's to close.
      fireEvent.click(within(rowNamed('الأصول')).getByRole('button', { name: 'إغلاق الأصول' }));
      await waitFor(() => expect(bodyRows()).toHaveLength(2));
    });

    it('a search shows the flat list the server pages, with no chevrons', async () => {
      const asked = serve();
      tree('/?search=%D8%AE%D8%B5%D9%85');
      expect(await screen.findByText(range('1–25', '105'))).toBeInTheDocument();
      expect(asked).toEqual(['?page=1&per_page=25&sort=code&search=خصم']);
      expect(screen.queryByRole('button', { name: /^فتح/ })).toBeNull();
    });
  });
});

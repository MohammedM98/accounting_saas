import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeAll, describe, expect, it } from 'vitest';
import { range } from '@/test/range';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { slowQuestion } from '@/test/closing';
import { meAnswers } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S2-05 Journal entries list (docs/screens/S2.md, PK-05-P4-01) on the API of PK-05-P3-05 to P3-07
// mocked as it answers (decisions 118 to 120): `GET /api/v1/journal-entries` pages, sorts and filters on
// the server and gives a draft's number and totals as null; `DELETE /api/v1/journal-entries/{id}`
// deletes a draft or answers 409 `entry_not_draft`; `GET …/export?format=xlsx` takes the same filters.
// The screen calculates nothing: every date, amount and count is the API's.

// Radix Select asks the browser for these; jsdom has none.
beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});

type Entry = {
  id: number;
  number: string | null;
  entry_date: string;
  type: string;
  status: 'draft' | 'posted' | 'reversed';
  description: string;
  reference: string | null;
  total_debit: string | null;
  total_credit: string | null;
  lines_count: number;
  branch: { id: number; name: string } | null;
  created_by: { id: number; name: string };
  posted_at: string | null;
  source_type: string | null;
  source_id: number | null;
};

const posted = (id: number, extra: Partial<Entry> = {}): Entry => ({
  id,
  number: `JV-2026-${String(id).padStart(5, '0')}`,
  entry_date: '2026-03-10',
  type: 'manual',
  status: 'posted',
  description: `قيد رقم ${id}`,
  reference: null,
  total_debit: '1500.0000',
  total_credit: '1500.0000',
  lines_count: 2,
  branch: { id: 1, name: 'الفرع الرئيسي' },
  created_by: { id: 1, name: 'سامر خليل' },
  posted_at: '2026-03-10T09:30:00Z',
  source_type: null,
  source_id: null,
  ...extra,
});

const draft = (id: number, extra: Partial<Entry> = {}): Entry =>
  posted(id, { number: null, status: 'draft', total_debit: null, total_credit: null, posted_at: null, description: `مسودة رقم ${id}`, ...extra });

const YEAR = { id: 7, name: '2026', start_date: '2026-01-01', end_date: '2026-12-31', status: 'open', closed_at: null, closed_by: null, closing_entry: null };

function api(entries: Entry[], { me = meAnswers.owner } = {}) {
  const state = { entries: entries.map((e) => ({ ...e })) };
  const calls: string[] = [];
  const sent: string[] = [];
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json(me)),
    http.get('*/api/v1/fiscal-years', () => HttpResponse.json({ data: [YEAR], meta: { page: 1, per_page: 100, total: 1, next_year: { name: '', start_date: '', end_date: '' } } })),
    http.get('*/api/v1/journal-entries/export', ({ request }) => {
      sent.push(`export ${decodeURIComponent(new URL(request.url).search)}`);
      return new HttpResponse('xlsx', { headers: { 'Content-Type': 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition': 'attachment; filename="journal.xlsx"' } });
    }),
    http.get('*/api/v1/journal-entries', ({ request }) => {
      const url = new URL(request.url);
      calls.push(decodeURIComponent(url.search));
      const q = url.searchParams;
      let rows = state.entries;
      if (q.get('filter[status]')) rows = rows.filter((e) => e.status === q.get('filter[status]'));
      if (q.get('filter[date_from]')) rows = rows.filter((e) => e.entry_date >= q.get('filter[date_from]')!);
      if (q.get('filter[date_to]')) rows = rows.filter((e) => e.entry_date <= q.get('filter[date_to]')!);
      const n = Number(q.get('page') ?? '1');
      const per = Number(q.get('per_page') ?? '25');
      return HttpResponse.json({ data: rows.slice((n - 1) * per, n * per), meta: { page: n, per_page: per, total: rows.length, currency_code: 'ILS' } });
    }),
    http.delete('*/api/v1/journal-entries/:id', ({ params }) => {
      sent.push(`delete ${String(params.id)}`);
      const row = state.entries.find((e) => String(e.id) === params.id)!;
      if (row.status !== 'draft') return HttpResponse.json({ message: 'القيد ليس مسودة', code: 'entry_not_draft' }, { status: 409 });
      state.entries = state.entries.filter((e) => e !== row);
      return HttpResponse.json({ data: { id: row.id, deleted: true } });
    }),
  );
  return { state, calls, sent };
}

function open(path = '/journal-entries') {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

const MARCH = '/journal-entries?filter[date_from]=2026-03-01&filter[date_to]=2026-03-31&filter[branch_id]=';
const table = () => screen.findByRole('table', { name: 'القيود اليومية' });
const bodyRows = (t: HTMLElement) => within(t).getAllByRole('row').filter((row) => row.closest('tbody'));
const rowOf = async (text: string) => bodyRows(await table()).find((row) => row.textContent?.includes(text))!;
const openMenu = (row: HTMLElement) => {
  const trigger = within(row).getByRole('button', { name: /^إجراءات/ });
  fireEvent.pointerDown(trigger, { button: 0, ctrlKey: false });
  return screen.findByRole('menu');
};

describe('S2-05 Journal entries list', () => {
  it('Given drafts and posted entries, when the status filter is "مسودة", then only drafts show and their number column reads "مسودة"', async () => {
    const { calls } = api([posted(1), draft(2), posted(3), draft(4)]);
    open(MARCH);
    expect(bodyRows(await table())).toHaveLength(4);
    fireEvent.click(screen.getAllByRole('combobox', { name: 'الحالة' })[0]!);
    fireEvent.click(await screen.findByRole('option', { name: 'مسودة' }));
    await waitFor(() => expect(bodyRows(screen.getByRole('table', { name: 'القيود اليومية' }))).toHaveLength(2));
    expect(calls.at(-1)).toContain('filter[status]=draft');
    for (const row of bodyRows(screen.getByRole('table', { name: 'القيود اليومية' }))) {
      const cells = within(row).getAllByRole('cell');
      expect(cells[0]).toHaveTextContent('مسودة');
      // A draft's base amounts are fixed only at posting (R-06): "—", never a sum of the browser's.
      expect(row).toHaveTextContent('—');
      expect(row).not.toHaveTextContent('JV-');
    }
  });

  it('Given a posted entry, when its row is clicked, then S2-07 opens, never S2-06', async () => {
    api([posted(5), draft(6)]);
    const router = open(MARCH);
    fireEvent.click(await rowOf('JV-2026-00005'));
    await waitFor(() => expect(router.state.location.pathname).toBe('/journal-entries/5'));
  });

  it('Given a data-entry user, when they open /journal-entries, then the 403 page shows (refused: no journal.view)', async () => {
    const { calls } = api([posted(1)], { me: meAnswers.data_entry });
    open();
    expect(await screen.findByRole('heading', { name: /لا تملك صلاحية/ })).toBeInTheDocument();
    expect(calls).toEqual([]);
  });

  it('Given 26 entries in March, when March is filtered, then 25 show and the pager reads "1–25 من 26"', async () => {
    const { calls } = api([...Array.from({ length: 26 }, (_, i) => posted(i + 1)), posted(40, { entry_date: '2026-04-02' })]);
    open(MARCH);
    expect(bodyRows(await table())).toHaveLength(25);
    expect(screen.getByText(range('1–25', '26'))).toBeInTheDocument();
    expect(calls[0]).toBe('?page=1&per_page=25&sort=-entry_date&filter[date_from]=2026-03-01&filter[date_to]=2026-03-31');
  });

  it("opens on the shell's fiscal year and branch, written into the address", async () => {
    const { calls } = api([posted(1)]);
    const router = open();
    await rowOf('JV-2026-00001');
    expect(decodeURIComponent(router.state.location.search)).toBe('?filter[branch_id]=&filter[date_from]=2026-01-01&filter[date_to]=2026-12-31');
    // The first call already carries the year: no read of every year first.
    expect(calls).toEqual(['?page=1&per_page=25&sort=-entry_date&filter[date_from]=2026-01-01&filter[date_to]=2026-12-31']);
  });

  it('the columns show what the API gives: number left to right, type and status in Arabic, the amount, lines and creator', async () => {
    api([posted(9, { type: 'opening', reference: 'REF-1', lines_count: 3 })]);
    open(MARCH);
    const row = await rowOf('JV-2026-00009');
    expect(within(row).getByText('JV-2026-00009').closest('[dir="ltr"]')).not.toBeNull();
    expect(row).toHaveTextContent('افتتاحي');
    expect(row).toHaveTextContent('مرحَّل');
    expect(row).toHaveTextContent('1,500.00');
    expect(row).toHaveTextContent('REF-1');
    expect(row).toHaveTextContent('سامر خليل');
    expect(within(row).getAllByRole('cell').some((cell) => cell.textContent === '3')).toBe(true);
  });

  it('on a phone each entry is a card: number (or "مسودة"), date, description, amount and the status badge', async () => {
    api([posted(1), draft(2)]);
    open(MARCH);
    await table();
    const [first, second] = within(screen.getByRole('list', { name: 'القيود اليومية' })).getAllByRole('listitem');
    for (const text of ['JV-2026-00001', '10/03/2026', 'قيد رقم 1', '1,500.00', 'مرحَّل']) expect(first).toHaveTextContent(text);
    for (const text of ['مسودة', '10/03/2026', 'مسودة رقم 2', '—']) expect(second).toHaveTextContent(text);
  });

  it('a draft opens S2-06 for journal.create, and its menu deletes it after asking', async () => {
    const { sent } = api([posted(1), draft(2)]);
    const router = open(MARCH);
    const row = await rowOf('مسودة رقم 2');
    expect(within(await rowOf('JV-2026-00001')).queryByRole('button', { name: /^إجراءات/ })).toBeNull();
    const menu = await openMenu(row);
    expect(within(menu).getByRole('menuitem', { name: 'تعديل' })).toBeInTheDocument();
    fireEvent.click(within(menu).getByRole('menuitem', { name: 'حذف' }));
    const dialog = await screen.findByRole('alertdialog');
    expect(sent).toEqual([]);
    fireEvent.click(within(dialog).getByRole('button', { name: 'حذف' }));
    await waitFor(() => expect(bodyRows(screen.getByRole('table', { name: 'القيود اليومية' }))).toHaveLength(1));
    expect(sent).toEqual(['delete 2']);
    fireEvent.click(await rowOf('JV-2026-00001'));
    await waitFor(() => expect(router.state.location.pathname).toBe('/journal-entries/1'));
  });

  it('a cancelled delete keeps its words while it closes and gives the focus back to its own row', async () => {
    api([posted(1), draft(2)]);
    open(MARCH);
    const cancel = slowQuestion();
    fireEvent.click(within(await openMenu(await rowOf('مسودة رقم 2'))).getByRole('menuitem', { name: 'حذف' }));
    await cancel('مسودة رقم 2');
    await waitFor(async () => expect(await rowOf('مسودة رقم 2')).toHaveFocus());
  });

  it('a draft row opens S2-06 at its edit route', async () => {
    api([draft(2)]);
    const router = open(MARCH);
    fireEvent.click(await rowOf('مسودة رقم 2'));
    await waitFor(() => expect(router.state.location.pathname).toBe('/journal-entries/2/edit'));
  });

  it('a viewer opens a draft in S2-07 and sees no قيد جديد and no row menu', async () => {
    api([draft(2)], { me: meAnswers.viewer });
    const router = open(MARCH);
    const row = await rowOf('مسودة رقم 2');
    expect(screen.queryByRole('link', { name: 'قيد جديد' })).toBeNull();
    expect(within(row).queryByRole('button', { name: /^إجراءات/ })).toBeNull();
    fireEvent.click(row);
    await waitFor(() => expect(router.state.location.pathname).toBe('/journal-entries/2'));
  });

  it('a read-only company sees no قيد جديد and no row menu', async () => {
    api([draft(2)], { me: meAnswers.read_only });
    open(MARCH);
    const row = await rowOf('مسودة رقم 2');
    expect(screen.queryByRole('link', { name: 'قيد جديد' })).toBeNull();
    expect(within(row).queryByRole('button', { name: /^إجراءات/ })).toBeNull();
  });

  it('an empty period says so and offers قيد جديد and مسح التصفية', async () => {
    api([]);
    open(MARCH);
    expect(await screen.findByText('لا قيود في هذه الفترة')).toBeInTheDocument();
    expect(screen.getAllByRole('link', { name: 'قيد جديد' }).length).toBeGreaterThan(1);
    expect(screen.getAllByRole('button', { name: 'مسح التصفية' }).length).toBeGreaterThan(0);
  });

  it('exports the list with the current filters', async () => {
    const { sent } = api([posted(1)]);
    const clicked: string[] = [];
    const click = HTMLAnchorElement.prototype.click;
    HTMLAnchorElement.prototype.click = function (this: HTMLAnchorElement) {
      clicked.push(this.download);
    };
    URL.createObjectURL ??= () => 'blob:journal';
    URL.revokeObjectURL ??= () => {};
    try {
      open(`${MARCH}&filter[status]=posted`);
      await rowOf('JV-2026-00001');
      fireEvent.click(screen.getByRole('button', { name: 'تصدير' }));
      await waitFor(() => expect(clicked).toEqual(['journal.xlsx']));
      expect(sent).toEqual(['export ?format=xlsx&filter[date_from]=2026-03-01&filter[date_to]=2026-03-31&filter[status]=posted']);
    } finally {
      HTMLAnchorElement.prototype.click = click;
    }
  });

  it('n opens قيد جديد when the focus is not in a field', async () => {
    api([posted(1)]);
    const router = open(MARCH);
    await rowOf('JV-2026-00001');
    fireEvent.keyDown(screen.getByRole('searchbox'), { key: 'n' });
    expect(router.state.location.pathname).toBe('/journal-entries');
    fireEvent.keyDown(document.body, { key: 'n' });
    await waitFor(() => expect(router.state.location.pathname).toBe('/journal-entries/new'));
  });

  it('n opens قيد جديد on the Arabic layout too (the key gives ى)', async () => {
    api([posted(1)]);
    const router = open(MARCH);
    await rowOf('JV-2026-00001');
    fireEvent.keyDown(document.body, { key: 'ى', code: 'KeyN' });
    await waitFor(() => expect(router.state.location.pathname).toBe('/journal-entries/new'));
  });

  it("follows the top bar's branch switch while the list is open", async () => {
    const { calls } = api([posted(1)]);
    server.use(
      http.get('*/api/v1/branches', () =>
        HttpResponse.json({
          data: [
            { id: 1, code: 'MAIN', name: 'الفرع الرئيسي', address: null, phone: null, is_default: true, is_active: true },
            { id: 2, code: 'RAM', name: 'فرع رام الله', address: null, phone: null, is_default: false, is_active: true },
          ],
          meta: { page: 1, per_page: 100, total: 2 },
        }),
      ),
    );
    const router = open();
    await rowOf('JV-2026-00001');
    // The top bar's switch, not the list's own branch filter (which reads "الفرع: الكل").
    fireEvent.click(screen.getAllByRole('combobox', { name: 'الفرع' }).find((box) => box.textContent === 'كل الفروع')!);
    fireEvent.click(await screen.findByRole('option', { name: 'فرع رام الله' }));
    await waitFor(() => expect(decodeURIComponent(router.state.location.search)).toBe('?filter[branch_id]=2&filter[date_from]=2026-01-01&filter[date_to]=2026-12-31'));
    await waitFor(() => expect(calls.at(-1)).toContain('filter[branch_id]=2'));
  });

  it('a failed export that is not the API\'s answer still says something', async () => {
    api([posted(1)]);
    server.use(http.get('*/api/v1/journal-entries/export', () => new HttpResponse('<html>Bad gateway</html>', { status: 502, headers: { 'Content-Type': 'text/html' } })));
    open(MARCH);
    await rowOf('JV-2026-00001');
    fireEvent.click(screen.getByRole('button', { name: 'تصدير' }));
    expect(await screen.findByText('تعذّر تصدير القيود')).toBeInTheDocument();
  });

  it('the partner filter lists the parties and narrows the list', async () => {
    const { calls } = api([posted(1)]);
    const searches: string[] = [];
    const PARTNER = { id: 71, code: 'C-001', name: 'شركة الأمل' };
    server.use(
      http.get('*/api/v1/partners', ({ request }) => {
        searches.push(new URL(request.url).search);
        return HttpResponse.json({ data: [PARTNER], meta: { page: 1, per_page: 25, total: 1 } });
      }),
      http.get('*/api/v1/partners/71', () => HttpResponse.json({ data: PARTNER })),
    );
    const router = open(MARCH);
    await rowOf('JV-2026-00001');
    fireEvent.click(screen.getByRole('combobox', { name: 'العميل / المورد' }));
    fireEvent.click(await screen.findByRole('option', { name: /شركة الأمل/ }));
    await waitFor(() => expect(calls.at(-1)).toContain('filter[partner_id]=71'));
    expect(new URLSearchParams(router.state.location.search).get('filter[partner_id]')).toBe('71');
    // A switched-off party still has entries: the filter offers every party.
    expect(searches.every((search) => !search.includes('is_active'))).toBe(true);
  });
});

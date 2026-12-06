import { render, screen, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { meAnswers } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S1-10 Roles and what each may do (docs/screens/S1.md, PK-02-P4-08), on `GET /api/v1/roles` of
// PK-02-P3-01 mocked as it answers: four rows, each with the abilities of conventions C5. The API
// half of example 3 (no write route for roles) is backend/tests/Feature/Core/RolesTest.php.

// Sent in the server's order (by id), not the screen's: the screen orders the columns by key.
const ROLES = [
  { id: 4, key: 'viewer', name_ar: 'مشاهد', is_system: true, abilities: meAnswers.viewer.data.abilities, users_count: 0 },
  { id: 1, key: 'owner', name_ar: 'مالك', is_system: true, abilities: meAnswers.owner.data.abilities, users_count: 1 },
  { id: 3, key: 'data_entry', name_ar: 'مدخل بيانات', is_system: true, abilities: meAnswers.data_entry.data.abilities, users_count: 2 },
  { id: 2, key: 'accountant', name_ar: 'محاسب', is_system: true, abilities: meAnswers.accountant.data.abilities, users_count: 3 },
];

function api({ me = meAnswers.owner, fail = false } = {}) {
  const calls: string[] = [];
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json(me)),
    http.get('*/api/v1/roles', () => {
      calls.push('roles');
      return fail ? HttpResponse.json({ message: 'خطأ', code: 'server_error' }, { status: 500 }) : HttpResponse.json({ data: ROLES });
    }),
  );
  return calls;
}

function open(path = '/roles') {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

const matrix = () => screen.findByRole('table', { name: 'الأدوار والصلاحيات' });
const rowOf = (table: HTMLElement, label: string) => within(table).getByRole('rowheader', { name: label }).closest('tr')!;
const cells = (row: HTMLElement) => within(row).getAllByRole('cell');

describe('S1-10 Roles and what each may do', () => {
  it('Given the matrix, when it opens, then journal.post reads "نعم" for owner and accountant and "—" for data entry and viewer, as in conventions C5', async () => {
    api();
    open();
    expect(await screen.findByRole('heading', { level: 1, name: 'الأدوار والصلاحيات' })).toBeInTheDocument();
    expect(screen.getByText('الأدوار ثابتة في الإصدار الأول ولا تُعدَّل')).toBeInTheDocument();
    const table = await matrix();
    const heads = within(table).getAllByRole('columnheader').map((head) => head.textContent);
    expect(heads[0]).toBe('الصلاحية');
    ['مالك', 'محاسب', 'مدخل بيانات', 'مشاهد'].forEach((name, column) => expect(heads[column + 1]).toContain(name));
    const post = cells(rowOf(table, 'ترحيل القيود اليومية'));
    expect(post.map((cell) => (within(cell).queryByText('نعم') ? 'نعم' : within(cell).getByText('—').textContent))).toEqual(['نعم', 'نعم', '—', '—']);
  });

  it('the abilities are grouped under the four headings, in the order of conventions C5', async () => {
    api();
    open();
    const table = await matrix();
    const groups = within(table).getAllByRole('rowheader').filter((head) => head.getAttribute('scope') === 'rowgroup');
    expect(groups.map((head) => head.textContent)).toEqual(['النظام والإعدادات', 'المحاسبة', 'المبيعات والمشتريات والنقد', 'التقارير']);
    // Every ability of C5 has a row: 32 abilities.
    expect(within(table).getAllByRole('rowheader').filter((head) => head.getAttribute('scope') === 'row')).toHaveLength(32);
    const viewReports = cells(rowOf(table, 'عرض التقارير'));
    expect(viewReports.map((cell) => (within(cell).queryByText('نعم') ? 'نعم' : '—'))).toEqual(['نعم', 'نعم', '—', 'نعم']);
  });

  it("each role's user count links to S1-08 filtered by that role", async () => {
    api();
    open();
    const table = await matrix();
    const link = within(table).getByRole('link', { name: /محاسب/ });
    expect(link).toHaveAttribute('href', '/users?filter%5Brole_id%5D=2');
    expect(link).toHaveTextContent('3 مستخدمين نشطين');
  });

  it('Given an accountant, when they open /roles, then the 403 page shows (refused: only the owner holds roles.view)', async () => {
    const calls = api({ me: meAnswers.accountant });
    open();
    expect(await screen.findByRole('heading', { name: /لا تملك صلاحية/ })).toBeInTheDocument();
    expect(calls).toEqual([]);
  });

  it('Given the owner, when they look for a way to change a role, then the screen has no edit control (refused)', async () => {
    api();
    open();
    await matrix();
    const main = screen.getByRole('main');
    expect(within(main).queryAllByRole('button')).toEqual([]);
    expect(within(main).queryAllByRole('textbox')).toEqual([]);
    expect(within(main).queryAllByRole('checkbox')).toEqual([]);
    expect(within(main).queryAllByRole('combobox')).toEqual([]);
    // The only links are the user counts, to the users list.
    for (const link of within(main).getAllByRole('link')) expect(link.getAttribute('href')).toMatch(/^\/users\?/);
  });

  it('a phone shows one card per role, listing what it may do', async () => {
    api();
    open();
    await matrix();
    const cards = screen.getAllByRole('region', { name: /^(مالك|محاسب|مدخل بيانات|مشاهد)$/ });
    expect(cards.map((card) => within(card).getByRole('heading', { level: 2 }).textContent)).toEqual(['مالك', 'محاسب', 'مدخل بيانات', 'مشاهد']);
    const viewer = cards[3]!;
    expect(within(viewer).getByText('عرض التقارير')).toBeInTheDocument();
    expect(within(viewer).queryByText('ترحيل القيود اليومية')).toBeNull();
  });

  it('a failed read shows the error block with a retry', { timeout: 10000 }, async () => {
    api({ fail: true });
    open();
    // Two retries of a server error first (providers.tsx), then the block.
    expect(await screen.findByText('تعذّر تحميل الأدوار', {}, { timeout: 6000 })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'إعادة المحاولة' })).toBeInTheDocument();
  });
});

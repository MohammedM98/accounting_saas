import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { meAnswers } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S1-07 My account, the sessions tab (docs/screens/S1.md, PK-02-P4-05), on the API of PK-02-P3-05
// mocked as it answers: `GET /api/v1/me/sessions` gives the live sessions, the current one first, at
// most 50 and not paged (`data[]` only, no `meta`); `DELETE /api/v1/me/sessions/{id}` ends one (404 for
// the current or an unknown one); `DELETE /api/v1/me/sessions` ends every other. The server half is
// backend/tests/Feature/Core/MySessionsTest.php.

type Session = { id: string; device: string; ip_address: string; last_activity: string; is_current: boolean };

const SESSIONS: Session[] = [
  { id: 'a1', device: 'Chrome على Windows', ip_address: '10.0.0.1', last_activity: '2026-12-06T08:30:00Z', is_current: true },
  { id: 'b2', device: 'Safari على iOS', ip_address: '10.0.0.2', last_activity: '2026-12-05T18:00:00Z', is_current: false },
  { id: 'c3', device: 'Firefox على Linux', ip_address: '10.0.0.3', last_activity: '2026-12-01T07:15:00Z', is_current: false },
];

function api() {
  const state = { sessions: [...SESSIONS] };
  const sent: string[] = [];
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json(meAnswers.owner)),
    http.get('*/api/v1/me/sessions', () => HttpResponse.json({ data: state.sessions })),
    http.delete('*/api/v1/me/sessions/:id', ({ params }) => {
      sent.push(`one ${String(params.id)}`);
      const row = state.sessions.find((s) => s.id === params.id && !s.is_current);
      if (!row) return HttpResponse.json({ message: 'الجلسة غير موجودة', code: 'not_found' }, { status: 404 });
      state.sessions = state.sessions.filter((s) => s !== row);
      return HttpResponse.json({ data: { ended: true } });
    }),
    http.delete('*/api/v1/me/sessions', () => {
      sent.push('others');
      state.sessions = state.sessions.filter((s) => s.is_current);
      return HttpResponse.json({ data: { ended: true } });
    }),
  );
  return { state, sent };
}

function open() {
  const router = createMemoryRouter(createRoutes(), { initialEntries: ['/account/sessions'] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
}

const table = () => screen.findByRole('table', { name: 'جلساتي' });

describe('S1-07 My account, the sessions tab', () => {
  it('ending the other sessions leaves the current row', async () => {
    const { sent } = api();
    open();

    const rows = within(await table()).getAllByRole('row');
    expect(rows).toHaveLength(4);
    // The current session is marked, by its word.
    expect(within(rows[1]!).getByText('الحالية')).toBeInTheDocument();
    expect(within(rows[1]!).getByText('Chrome على Windows')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'إنهاء كل الجلسات الأخرى' }));
    const dialog = await screen.findByRole('alertdialog');
    expect(sent).toEqual([]);
    fireEvent.click(within(dialog).getByRole('button', { name: 'إنهاء الجلسات الأخرى' }));

    await waitFor(() => expect(within(screen.getByRole('table', { name: 'جلساتي' })).getAllByRole('row')).toHaveLength(2));
    expect(sent).toEqual(['others']);
    const left = screen.getByRole('table', { name: 'جلساتي' });
    expect(within(left).getByText('Chrome على Windows')).toBeInTheDocument();
    expect(within(left).queryByText('Safari على iOS')).not.toBeInTheDocument();
    expect(await screen.findByText('أُنهيت جلساتك الأخرى')).toBeInTheDocument();
  });

  it('ends one other session from its row; the current row has nothing to end', async () => {
    const { sent } = api();
    open();

    const rows = within(await table()).getAllByRole('row');
    expect(within(rows[1]!).queryByRole('button', { name: /إجراءات/ })).not.toBeInTheDocument();
    fireEvent.keyDown(within(rows[2]!).getByRole('button', { name: /إجراءات/ }), { key: 'Enter' });
    fireEvent.click(await screen.findByRole('menuitem', { name: 'إنهاء' }));

    await waitFor(() => expect(screen.queryByText('Safari على iOS')).not.toBeInTheDocument());
    expect(sent).toEqual(['one b2']);
    expect(within(screen.getByRole('table', { name: 'جلساتي' })).getByText('Firefox على Linux')).toBeInTheDocument();
    expect(await screen.findByText('أُنهيت الجلسة')).toBeInTheDocument();
  });

  it('shows the address left to right and the last activity in Hebron time, with no pager', async () => {
    api();
    open();

    const shown = await table();
    expect(within(shown).getByText('10.0.0.2').closest('[dir="ltr"]')).not.toBeNull();
    expect(within(shown).getByText('06/12/2026 10:30')).toBeInTheDocument();
    expect(screen.queryByRole('navigation', { name: 'التنقّل بين الصفحات' })).not.toBeInTheDocument();
  });

  it('a session that has ended meanwhile is said at the top and the list is read again', async () => {
    const { state } = api();
    open();

    const rows = within(await table()).getAllByRole('row');
    // Ended from another browser after this list was read.
    state.sessions = state.sessions.filter((s) => s.id !== 'b2');
    fireEvent.keyDown(within(rows[2]!).getByRole('button', { name: /إجراءات/ }), { key: 'Enter' });
    fireEvent.click(await screen.findByRole('menuitem', { name: 'إنهاء' }));

    expect(await screen.findByText('الجلسة غير موجودة')).toBeInTheDocument();
    await waitFor(() => expect(screen.queryByText('Safari على iOS')).not.toBeInTheDocument());
  });
});

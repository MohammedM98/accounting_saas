import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { http, HttpResponse, type JsonBodyType } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeAll, describe, expect, it } from 'vitest';
import { Providers } from '@/app/providers';
import { createRoutes } from '@/app/router';
import { meAnswers } from '@/test/mocks/me';
import { server } from '@/test/setup';

// S2-07 Journal entry view and print (docs/screens/S2.md, PK-05-P4-04) on the API of PK-05-P3-05 and
// P3-07 mocked as it answers: `GET /api/v1/journal-entries/{id}` with `can` (the server's: false for a
// viewer, a document's entry and a reversed one), `POST …/reverse` (201 the new entry; 409
// `already_reversed`, 409 `period_locked` on `entry_date`, 422 on `entry_date`) and `GET …/export`. The
// screen calculates nothing: the totals and the reversal's total are the entry's head.

beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});
afterEach(cleanup);

const line = (no: number, id: number, code: string, name: string, debit: string | null, credit: string | null) => ({
  line_no: no,
  account: { id, code, name_ar: name, is_control: false },
  partner: null as { id: number; code: string; name: string } | null,
  cost_center: null,
  description: null,
  currency: { id: 1, code: 'ILS', decimal_places: 2 },
  exchange_rate: '1.00000000',
  debit,
  credit,
  base_debit: debit ?? '0.0000',
  base_credit: credit ?? '0.0000',
});

const entry = (id: number, extra: Record<string, unknown> = {}) => ({
  id,
  number: `JV-2026-0000${id}`,
  entry_date: '2026-02-10',
  type: 'manual',
  status: 'posted',
  description: 'إثبات مبيعات نقدية',
  reference: 'REF-77',
  branch: { id: 1, name: 'الفرع الرئيسي' },
  period: { id: 2, name: 'شباط 2026' },
  fiscal_year: { id: 7, name: '2026' },
  source_type: null,
  source_id: null,
  source_number: null,
  reversal_of: null,
  reversed_by: null,
  total_debit: '1500.0000',
  total_credit: '1500.0000',
  created_by: { id: 1, name: 'سامر خليل' },
  posted_by: { id: 1, name: 'سامر خليل' },
  posted_at: '2026-02-10T09:30:00.000000Z',
  can: { update: false, post: false, reverse: true, delete: false },
  lines: [line(1, 11, '1101', 'الصندوق الرئيسي', '1500.0000', null), line(2, 41, '4101', 'المبيعات', null, '1500.0000')],
  ...extra,
});

type Answer = { status: number; body: JsonBodyType };

function api({ me = meAnswers.owner as JsonBodyType, entries = [] as ReturnType<typeof entry>[], reverse }: { me?: JsonBodyType; entries?: ReturnType<typeof entry>[]; reverse?: Answer } = {}) {
  const sent: { path: string; body?: unknown }[] = [];
  const state = { entries: [...entries] };
  server.use(
    http.get('*/api/v1/me', () => HttpResponse.json(me)),
    http.get('*/api/v1/settings/logo', () => new HttpResponse(null, { status: 404 })),
    http.get('*/api/v1/journal-entries/:id/export', ({ params, request }) => {
      sent.push({ path: `export ${String(params.id)} ${new URL(request.url).search}` });
      return new HttpResponse('%PDF', { headers: { 'Content-Type': 'application/pdf', 'Content-Disposition': 'attachment; filename="JV.pdf"' } });
    }),
    http.get('*/api/v1/journal-entries/:id', ({ params }) => {
      const found = state.entries.find((e) => String(e.id) === params.id);
      return found ? HttpResponse.json({ data: found }) : HttpResponse.json({ message: 'غير موجود', code: 'not_found' }, { status: 404 });
    }),
    http.post('*/api/v1/journal-entries/:id/reverse', async ({ params, request }) => {
      const body = (await request.json()) as { entry_date: string; description: string };
      sent.push({ path: `reverse ${String(params.id)}`, body });
      if (reverse) return HttpResponse.json(reverse.body, { status: reverse.status });
      const made = entry(9, { type: 'reversal', entry_date: body.entry_date, description: body.description, reversal_of: { id: Number(params.id), number: `JV-2026-0000${String(params.id)}` }, can: { update: false, post: false, reverse: false, delete: false } });
      state.entries.push(made);
      return HttpResponse.json({ data: made }, { status: 201 });
    }),
  );
  return { sent };
}

function open(path: string) {
  const router = createMemoryRouter(createRoutes(), { initialEntries: [path] });
  render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
  return router;
}

const heading = (number: string) => screen.findByRole('heading', { level: 1, name: new RegExp(number) });
const headerRegion = () => document.querySelector<HTMLElement>('[data-region="header"]')!;

async function openReversal() {
  fireEvent.click(await screen.findByRole('button', { name: 'عكس القيد' }));
  return screen.findByRole('dialog', { name: 'عكس القيد' });
}

describe('S2-07 Journal entry view and print', () => {
  it('Given an entry made by a sales invoice, when the view opens, then there is no "عكس القيد" and the banner links to the invoice', async () => {
    api({ entries: [entry(4, { type: 'sales_invoice', source_type: 'invoices', source_id: 5, source_number: 'SI-2026-00003', can: { update: false, post: false, reverse: false, delete: false } })] });
    open('/journal-entries/4');
    await heading('JV-2026-00004');
    expect(screen.queryByRole('button', { name: 'عكس القيد' })).not.toBeInTheDocument();
    const banner = document.querySelector<HTMLElement>('[data-region="banners"]')!;
    expect(banner).toHaveTextContent('أنشأ هذا القيد مستند: فاتورة مبيعات SI-2026-00003، ويُعكس من المستند نفسه');
    expect(within(banner).getByRole('link', { name: /SI-2026-00003/ })).toHaveAttribute('href', '/invoices/5');
    // The name comes before the number: the link takes its direction from its own first letter, not forced left to right.
    expect(within(banner).getByText('فاتورة مبيعات SI-2026-00003')).not.toHaveAttribute('dir', 'ltr');
  });

  it('Given a manual entry reversed once, when it is reversed again, then it is refused with already_reversed', async () => {
    const message = 'هذا القيد معكوس من قبل';
    // The page was opened before someone else reversed it: its `can` still allows the reversal.
    const { sent } = api({ entries: [entry(7)], reverse: { status: 409, body: { message, code: 'already_reversed', errors: {} } } });
    open('/journal-entries/7');
    const dialog = await openReversal();
    fireEvent.click(within(dialog).getByRole('button', { name: 'عكس' }));
    expect(await within(dialog).findByText(message)).toBeInTheDocument();
    expect(sent.filter((call) => call.path === 'reverse 7')).toHaveLength(1);
  });

  it('a reversed entry has no "عكس القيد" and its banner links to the reversing entry', async () => {
    api({ entries: [entry(7, { status: 'reversed', reversed_by: { id: 9, number: 'JV-2026-00009' }, can: { update: false, post: false, reverse: false, delete: false } })] });
    open('/journal-entries/7');
    await heading('JV-2026-00007');
    expect(screen.queryByRole('button', { name: 'عكس القيد' })).not.toBeInTheDocument();
    const banner = document.querySelector<HTMLElement>('[data-region="banners"]')!;
    expect(banner).toHaveTextContent('هذا القيد معكوس بالقيد JV-2026-00009');
    expect(within(banner).getByRole('link', { name: /JV-2026-00009/ })).toHaveAttribute('href', '/journal-entries/9');
  });

  it('a reversal made by a voucher names the voucher and does not say it is reversed from it', async () => {
    api({ entries: [entry(6, { type: 'reversal', source_type: 'vouchers', source_id: 3, reversal_of: { id: 2, number: 'JV-2026-00002' }, can: { update: false, post: false, reverse: false, delete: false } })] });
    open('/journal-entries/6');
    await heading('JV-2026-00006');
    const banner = document.querySelector<HTMLElement>('[data-region="banners"]')!;
    expect(banner).toHaveTextContent('أنشأ هذا القيد مستند: سند');
    expect(banner).not.toHaveTextContent('ويُعكس من المستند نفسه');
    expect(within(banner).getByRole('link', { name: 'سند' })).toHaveAttribute('href', '/vouchers/3');
  });

  it('the reversal date is never proposed before the entry date', async () => {
    api({ entries: [entry(7, { entry_date: '2099-12-20' })] });
    open('/journal-entries/7');
    const dialog = await openReversal();
    expect(within(dialog).getByLabelText(/^تاريخ القيد العاكس/, { selector: 'input' })).toHaveValue('20/12/2099');
  });

  it('Given March is locked, when the accountant reverses a February entry with a reversal dated 10/03/2026, then it is refused with period_locked beside the date', async () => {
    const message = 'الفترة مقفلة، لا تقبل قيوداً';
    const { sent } = api({ me: meAnswers.accountant as JsonBodyType, entries: [entry(7)], reverse: { status: 409, body: { message, code: 'period_locked', errors: { entry_date: [message] } } } });
    open('/journal-entries/7');
    const dialog = await openReversal();
    const date = within(dialog).getByLabelText(/^تاريخ القيد العاكس/, { selector: 'input' });
    // Focus starts on the date (part 7).
    await waitFor(() => expect(date).toHaveFocus());
    fireEvent.change(date, { target: { value: '10/03/2026' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'عكس' }));
    await waitFor(() => expect(date).toHaveAccessibleDescription(message));
    expect(date).toHaveAttribute('aria-invalid', 'true');
    expect(sent.find((call) => call.path === 'reverse 7')?.body).toEqual({ entry_date: '2026-03-10', description: 'عكس القيد JV-2026-00007' });
  });

  it('Given the opening entry of 01/01/2026, when its reversal dialog opens, then the date is 01/01/2026 and cannot be changed', async () => {
    api({ entries: [entry(3, { type: 'opening', entry_date: '2026-01-01' })] });
    open('/journal-entries/3');
    const dialog = await openReversal();
    const date = within(dialog).getByLabelText(/^تاريخ القيد العاكس/, { selector: 'input' });
    expect(date).toHaveValue('01/01/2026');
    expect(date).toHaveAttribute('readonly');
  });

  it('the reversal dialog says what will be booked with the entry total, and the reversing entry opens', async () => {
    const { sent } = api({ entries: [entry(7)] });
    const router = open('/journal-entries/7');
    const dialog = await openReversal();
    fireEvent.change(within(dialog).getByLabelText(/^تاريخ القيد العاكس/, { selector: 'input' }), { target: { value: '20/02/2026' } });
    expect(dialog).toHaveTextContent('سيُرحَّل قيد جديد بتاريخ 20/02/2026 يعكس كل سطر من سطور هذا القيد (المدين دائناً والدائن مديناً) بمجموع 1,500.00 بعملة الأساس، ويأخذ رقماً من سلسلة JV، ويصبح هذا القيد معكوساً. لا يمكن التراجع عن ذلك إلا بقيد آخر.');
    fireEvent.click(within(dialog).getByRole('button', { name: 'عكس' }));
    await waitFor(() => expect(router.state.location.pathname).toBe('/journal-entries/9'));
    expect(await screen.findByText('رُحِّل القيد العاكس JV-2026-00009')).toBeInTheDocument();
    expect(sent.find((call) => call.path === 'reverse 7')?.body).toEqual({ entry_date: '2026-02-20', description: 'عكس القيد JV-2026-00007' });
    await heading('JV-2026-00009');
    const banner = document.querySelector<HTMLElement>('[data-region="banners"]')!;
    expect(banner).toHaveTextContent('هذا القيد يعكس القيد JV-2026-00007');
  });

  it('shows the head, the lines with ledger links and the totals as the API gives them', async () => {
    api({ entries: [entry(7)] });
    open('/journal-entries/7');
    await heading('JV-2026-00007');
    const info = document.querySelector<HTMLElement>('[data-region="info"]')!;
    for (const text of ['10/02/2026', 'شباط 2026', '2026', 'يدوي', 'الفرع الرئيسي', 'REF-77', 'إثبات مبيعات نقدية', 'سامر خليل']) expect(info).toHaveTextContent(text);
    const lines = document.querySelector<HTMLElement>('[data-region="lines"]')!;
    expect(within(lines).getAllByRole('link', { name: /الصندوق الرئيسي/ })[0]).toHaveAttribute('href', '/reports/general-ledger?account_id=11&date_from=2026-02-10&date_to=2026-02-10');
    const totals = screen.getByRole('group', { name: 'مجاميع القيد' });
    expect(totals).toHaveTextContent('مجموع المدين');
    expect(within(totals).getAllByText('1,500.00')).toHaveLength(2);
    // The history opens S1-13 on this entry (decision 77).
    expect(within(headerRegion()).getByRole('link', { name: 'السجل' })).toHaveAttribute('href', '/audit-log?auditable_type=journal_entries&auditable_id=7&label=JV-2026-00007');
  });

  it('a draft shows "مسودة" and "تعديل", no "عكس القيد", and no totals until it is posted', async () => {
    api({ entries: [entry(5, { number: null, status: 'draft', period: null, fiscal_year: null, total_debit: null, total_credit: null, posted_by: null, posted_at: null, can: { update: true, post: true, reverse: false, delete: true } })] });
    open('/journal-entries/5');
    expect(await screen.findByRole('heading', { level: 1, name: 'مسودة قيد يومية' })).toBeInTheDocument();
    expect(within(headerRegion()).getByRole('link', { name: 'تعديل' })).toHaveAttribute('href', '/journal-entries/5/edit');
    expect(screen.queryByRole('button', { name: 'عكس القيد' })).not.toBeInTheDocument();
    expect(within(screen.getByRole('group', { name: 'مجاميع القيد' })).getAllByText('—')).toHaveLength(2);
  });

  it('PDF downloads the entry from the export route', async () => {
    const { sent } = api({ entries: [entry(7)] });
    open('/journal-entries/7');
    await heading('JV-2026-00007');
    fireEvent.click(within(headerRegion()).getByRole('button', { name: 'PDF' }));
    await waitFor(() => expect(sent.map((call) => call.path)).toContain('export 7 ?format=pdf'));
  });

  it('Given a posted entry, when the user prints it, then the page holds the company header, the lines, the totals and the signature lines, and no button', async () => {
    api({ entries: [entry(7)] });
    open('/journal-entries/7/print');
    const sheet = await waitFor(() => {
      const found = document.querySelector<HTMLElement>('[data-print-sheet]');
      expect(found).not.toBeNull();
      expect(found).toHaveTextContent('الصندوق الرئيسي');
      return found!;
    });
    expect(sheet).toHaveTextContent('شركة النور للتجارة');
    expect(sheet).toHaveTextContent('562871234');
    expect(within(sheet).getByRole('heading', { name: /قيد يومية/ })).toHaveTextContent('JV-2026-00007');
    expect(sheet).toHaveTextContent('10/02/2026');
    expect(sheet).toHaveTextContent('المبيعات');
    expect(within(sheet).getByRole('group', { name: 'مجاميع القيد' })).toHaveTextContent('1,500.00');
    for (const word of ['أعدّه', 'رحّله', 'اعتمده']) expect(sheet).toHaveTextContent(word);
    expect(within(sheet).queryAllByRole('button')).toHaveLength(0);
    expect(within(sheet).queryAllByRole('link')).toHaveLength(0);
  });

  it('Given a viewer, when they open a posted entry, then they see it with "طباعة" and "PDF" only', async () => {
    api({ me: meAnswers.viewer as JsonBodyType, entries: [entry(7, { can: { update: false, post: false, reverse: false, delete: false } })] });
    open('/journal-entries/7');
    await heading('JV-2026-00007');
    const header = headerRegion();
    expect(within(header).getAllByRole('button').map((b) => b.textContent)).toEqual(['طباعة', 'PDF']);
    expect(within(header).queryAllByRole('link')).toHaveLength(0);
  });

  it('an entry that names no party prints without the partner column', async () => {
    api({ entries: [entry(7)] });
    open('/journal-entries/7/print');
    const sheet = await screen.findByRole('table', { name: 'سطور القيد' });
    const headers = within(sheet).getAllByRole('columnheader').map((header) => header.textContent);
    expect(headers.slice(0, 3)).toEqual(['#', 'الحساب', 'مركز التكلفة']);
  });

  it('each line shows its partner beside the account, on the screen and on the sheet', async () => {
    const lines = [{ ...line(1, 21, '1102', 'ذمم العملاء', '1500.0000', null), partner: { id: 71, code: 'C-001', name: 'شركة الأمل' } }, line(2, 41, '4101', 'المبيعات', null, '1500.0000')];
    api({ entries: [entry(7, { lines })] });
    open('/journal-entries/7');
    await heading('JV-2026-00007');
    const tables = [...document.querySelectorAll('table')].filter((table) => within(table).queryAllByRole('columnheader', { hidden: true }).length > 0);
    expect(tables.length).toBeGreaterThan(1);
    for (const table of tables) {
      const headers = within(table).getAllByRole('columnheader', { hidden: true }).map((header) => header.textContent);
      expect(headers.slice(1, 4)).toEqual(['الحساب', 'العميل / المورد', 'مركز التكلفة']);
      const [, first, second] = within(table).getAllByRole('row', { hidden: true });
      expect(within(first!).getAllByRole('cell', { hidden: true })[2]).toHaveTextContent('شركة الأمل');
      expect(within(second!).getAllByRole('cell', { hidden: true })[2]).toHaveTextContent('—');
    }
  });
});

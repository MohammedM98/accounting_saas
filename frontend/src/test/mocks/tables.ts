import { delay, http, HttpResponse } from 'msw';
import type { Money } from '@/lib/money';
import { invoices } from './foundations';
import { pickerPartners } from './pickers';

// The list endpoint DataTable's example asks on /dev/components (PK-00-P4-15), answered as C4 says:
// the mock is the server, so it sorts, filters and pages (PK-00-P4-16: `search`, `filter[status]`,
// `filter[date_from]`, `filter[date_to]`, `filter[overdue]`; PK-00-P4-17: `filter[partner_id]`) and
// gives `meta.totals`; amounts stay strings with four places. Three more endpoints hold the other
// states: one that never answers, one empty, one failing.

type Status = (typeof invoices)[number]['status'];

export type SalesInvoice = {
  id: number;
  number: string | null;
  invoice_date: string;
  due_date: string;
  partner: { name: string };
  total: Money;
  status: Status;
  currency: { code: string; decimal_places: number };
};

const CURRENCIES = [
  { code: 'ILS', decimal_places: 2 },
  { code: 'JOD', decimal_places: 3 },
  { code: 'USD', decimal_places: 2 },
];

// The ten foundation invoices, then twenty-two older ones with the same names and amounts, so the
// list has two pages of 25.
const salesInvoices: SalesInvoice[] = Array.from({ length: 32 }, (_, i) => {
  const row = invoices[i % invoices.length]!;
  const older = i >= invoices.length;
  const day = String(28 - (i % 28)).padStart(2, '0');
  return {
    id: 131 - i,
    number: older ? `SI-2026-${String(34 - (i - invoices.length)).padStart(5, '0')}` : row.number,
    invoice_date: older ? `2026-10-${day}` : row.invoice_date,
    due_date: older ? `2026-11-${day}` : row.due_date,
    partner: { name: row.partner },
    total: row.total,
    status: older && row.status === 'draft' ? 'approved' : row.status,
    currency: CURRENCIES[i % CURRENCIES.length]!,
  };
});

const SORTS: Record<string, (row: SalesInvoice) => string> = {
  number: (row) => row.number ?? '',
  invoice_date: (row) => row.invoice_date,
  total: (row) => row.total,
};

/** The mock's "today", so the overdue filter gives the same rows on every run. */
const TODAY = '2026-11-30';
const OPEN: Status[] = ['approved', 'partially_paid'];

/**
 * The sum of four-place amounts, as the server's bcmath gives it: the mock stands in for the server
 * (the screen never sums, C6), and adds exact integers of ten-thousandths, never floats.
 */
function sum(amounts: string[]): Money {
  const units = amounts.reduce((acc, amount) => acc + BigInt(amount.replace('.', '')), 0n);
  const sign = units < 0n ? '-' : '';
  const digits = (units < 0n ? -units : units).toString().padStart(5, '0');
  return `${sign}${digits.slice(0, -4)}.${digits.slice(-4)}`;
}

/** The filters of C4 that the list on /dev/components sends, from FilterBar. */
function filtered(url: URL): SalesInvoice[] {
  const q = url.searchParams;
  const search = q.get('search')?.trim();
  const status = q.get('filter[status]');
  const from = q.get('filter[date_from]');
  const to = q.get('filter[date_to]');
  const partnerId = q.get('filter[partner_id]');
  const partner = partnerId && pickerPartners.find((p) => String(p.id) === partnerId);
  return salesInvoices.filter(
    (row) =>
      (!search || (row.number ?? '').includes(search) || row.partner.name.includes(search)) &&
      (!status || row.status === status) &&
      (!from || row.invoice_date >= from) &&
      (!to || row.invoice_date <= to) &&
      (!partnerId || (partner && row.partner.name === partner.name)) &&
      (q.get('filter[overdue]') !== '1' || (OPEN.includes(row.status) && row.due_date < TODAY)),
  );
}

export const tableHandlers = [
  http.get('*/api/v1/dev/sales-invoices', ({ request }) => {
    const url = new URL(request.url);
    // As C4: page from 1, per_page 25 by default and 100 at most.
    const page = Math.max(1, Number.parseInt(url.searchParams.get('page') ?? '', 10) || 1);
    const perPage = Math.min(Number.parseInt(url.searchParams.get('per_page') ?? '', 10) || 25, 100);
    const sort = url.searchParams.get('sort') ?? '';
    const by = SORTS[sort.replace(/^-/, '')];
    const found = filtered(url);
    const rows = by
      ? [...found].sort((a, b) => by(a).localeCompare(by(b), 'en', { numeric: true }) * (sort.startsWith('-') ? -1 : 1))
      : found;
    // The totals are over the whole filter, not the page (S3, the totals row).
    const totals = { total: sum(rows.map((row) => row.total)) };
    return HttpResponse.json({ data: rows.slice((page - 1) * perPage, page * perPage), meta: { page, per_page: perPage, total: rows.length, totals } });
  }),
  http.get('*/api/v1/dev/loading', async () => {
    await delay('infinite');
    return HttpResponse.json({});
  }),
  http.get('*/api/v1/dev/empty', () => HttpResponse.json({ data: [], meta: { page: 1, per_page: 25, total: 0 } })),
  // A client error is shown at once, never retried (app/providers.tsx); with no message, the table's own.
  http.get('*/api/v1/dev/error', () => HttpResponse.json({ message: '' }, { status: 404 })),
];

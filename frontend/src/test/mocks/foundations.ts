import type { Money } from '@/lib/money';

// Placeholder answers for the foundation dev pages (PK-00-P4-09), written as the API writes them (conventions C2
// and C4): amounts are strings with four places, every total and figure is given, nothing is summed
// here or on the page. Names, numbers and amounts of different lengths, with a negative and a zero.

export type InvoiceStatus = 'draft' | 'approved' | 'partially_paid' | 'paid' | 'cancelled';

export type InvoiceRow = {
  id: number;
  number: string | null;
  invoice_date: string;
  partner: string;
  due_date: string;
  total: Money;
  remaining: Money;
  status: InvoiceStatus;
};

export const invoices: InvoiceRow[] = [
  { id: 131, number: null, invoice_date: '2026-11-28', partner: 'مؤسسة الريان للتجارة', due_date: '2026-12-28', total: '4250.0000', remaining: '4250.0000', status: 'draft' },
  { id: 130, number: 'SI-2026-00042', invoice_date: '2026-11-27', partner: 'شركة النور للمقاولات', due_date: '2026-12-27', total: '18740.5000', remaining: '18740.5000', status: 'approved' },
  { id: 129, number: 'SI-2026-00041', invoice_date: '2026-11-25', partner: 'صيدلية الشفاء', due_date: '2026-12-10', total: '962.7500', remaining: '462.7500', status: 'partially_paid' },
  { id: 128, number: 'SI-2026-00040', invoice_date: '2026-11-22', partner: 'مطعم بيت جدّي', due_date: '2026-12-07', total: '3120.0000', remaining: '0.0000', status: 'paid' },
  { id: 127, number: 'SI-2026-00039', invoice_date: '2026-11-20', partner: 'Al-Quds Trading Co.', due_date: '2026-11-30', total: '126480.0000', remaining: '126480.0000', status: 'approved' },
  { id: 126, number: 'SI-2026-00038', invoice_date: '2026-11-18', partner: 'مكتبة الأندلس', due_date: '2026-12-18', total: '75.2500', remaining: '0.0000', status: 'cancelled' },
  { id: 125, number: null, invoice_date: '2026-11-17', partner: 'شركة الأفق للبرمجيات', due_date: '2026-12-17', total: '9800.0000', remaining: '9800.0000', status: 'draft' },
  { id: 124, number: 'SI-2026-00037', invoice_date: '2026-11-14', partner: 'مخابز الخليل الحديثة', due_date: '2026-11-29', total: '2415.6000', remaining: '1415.6000', status: 'partially_paid' },
  { id: 123, number: 'SI-2026-00036', invoice_date: '2026-11-12', partner: 'شركة الضياء للأدوات الكهربائية', due_date: '2026-11-27', total: '5630.0000', remaining: '5630.0000', status: 'approved' },
  { id: 122, number: 'SI-2026-00035', invoice_date: '2026-11-10', partner: 'مزارع الأغوار', due_date: '2026-12-10', total: '14.5000', remaining: '0.0000', status: 'paid' },
];

/** `meta` of the list answer: the page, the total, the strip's figures and the page totals. */
export const invoiceMeta = {
  page: 1,
  per_page: 10,
  last_page: 13,
  from: 1,
  to: 10,
  total: 128,
  page_totals: { total: '171488.6000' as Money, remaining: '166778.8500' as Money },
  stats: {
    count: { value: '128', change: '+12.5%' },
    invoiced: { value: '184250.0000' as Money, change: '+8.2%' },
    collected: { value: '142310.4000' as Money, change: '-3.1%' },
    overdue: { value: '23415.6000' as Money },
  },
};

export type LedgerRow = {
  id: number;
  kind: 'opening' | 'line' | 'closing';
  date: string | null;
  number: string | null;
  description: string;
  debit: Money | null;
  credit: Money | null;
  /** The running balance, signed: debit positive. Given by the API for every row. */
  balance: Money;
  locked?: boolean;
};

export const ledger: LedgerRow[] = [
  { id: 0, kind: 'opening', date: null, number: null, description: 'رصيد افتتاحي', debit: null, credit: null, balance: '12500.0000' },
  { id: 1, kind: 'line', date: '2026-03-01', number: 'JE-2026-00118', description: 'قبض من مطعم بيت جدّي', debit: '3120.0000', credit: null, balance: '15620.0000', locked: true },
  { id: 2, kind: 'line', date: '2026-03-04', number: 'JE-2026-00124', description: 'دفع إيجار المحل لشهر آذار', debit: null, credit: '4500.0000', balance: '11120.0000', locked: true },
  { id: 3, kind: 'line', date: '2026-03-09', number: 'JE-2026-00131', description: 'إيداع في البنك العربي', debit: null, credit: '11200.0000', balance: '-80.0000' },
  { id: 4, kind: 'line', date: '2026-03-12', number: 'JE-2026-00137', description: 'قبض من صيدلية الشفاء', debit: '500.0000', credit: null, balance: '420.0000' },
  { id: 5, kind: 'line', date: '2026-03-18', number: 'JE-2026-00142', description: 'مصاريف نقل', debit: null, credit: '0.0000', balance: '420.0000' },
  { id: 6, kind: 'line', date: '2026-03-27', number: 'JE-2026-00150', description: 'قبض من شركة القدس للتجارة', debit: '26480.0000', credit: null, balance: '26900.0000' },
  { id: 7, kind: 'closing', date: null, number: null, description: 'رصيد ختامي', debit: null, credit: null, balance: '26900.0000' },
];

export const ledgerMeta = {
  totals: { debit: '30100.0000' as Money, credit: '15700.0000' as Money },
  stats: {
    opening: { value: '12500.0000' as Money, side: 'debit' as const },
    debit: { value: '30100.0000' as Money, change: '+18.4%' },
    credit: { value: '15700.0000' as Money, change: '-6.0%' },
    closing: { value: '26900.0000' as Money, side: 'debit' as const },
  },
};

export const dashboardStats = {
  cash: { value: '86420.5000' as Money, change: '+4.6%' },
  receivables: { value: '161149.4500' as Money, change: '+9.3%' },
  payables: { value: '48215.0000' as Money, change: '-2.4%' },
  profit: { value: '-3260.7500' as Money, change: null },
};

/** The lists the report bar and the dashboard filters choose from (PK-03, PK-04 and PK-05 serve them). */
export const filterLists = {
  branches: [
    { id: 1, name: 'الفرع الرئيسي' },
    { id: 2, name: 'رام الله' },
  ],
  costCenters: [{ id: 10, name: 'المعرض' }],
  accounts: [
    { id: 1101, code: '1101', name: 'الصندوق الرئيسي' },
    { id: 1111, code: '1111', name: 'البنك العربي' },
  ],
};

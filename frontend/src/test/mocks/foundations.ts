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

// PK-00-P4-10: the form, document, tree and settings foundations.

/** `GET /api/v1/users/:id` as S1-09 reads it. */
export const userRecord = {
  name: 'سلمى الخطيب',
  email: 'salma.khatib@alrayan.ps',
  phone: '+970 59 214 3381',
  role_id: 3,
  branch_id: 1,
  is_active: true,
  two_factor_enabled: false,
  last_login_at: '2026-11-29T06:42:00Z',
};

export const roles = [
  { id: 1, name: 'المالك' },
  { id: 2, name: 'محاسب' },
  { id: 3, name: 'مدخل بيانات' },
  { id: 4, name: 'مشاهد' },
];

export type EntryLine = {
  id: number;
  account: { code: string; name: string };
  partner: string | null;
  cost_center: string | null;
  description: string | null;
  currency: string;
  rate: string | null;
  debit: Money | null;
  credit: Money | null;
  base_debit: Money | null;
  base_credit: Money | null;
};

/** A journal entry as `GET /api/v1/journal-entries/:id` gives it, with the totals of its head. */
export const journalEntry = {
  id: 42,
  number: 'JV-2026-00042',
  entry_date: '2026-03-09',
  period: 'آذار 2026',
  fiscal_year: '2026',
  type: 'قيد يدوي',
  branch: 'الفرع الرئيسي',
  reference: 'DEP-0309',
  description: 'إيداع مقبوضات الأسبوع في البنك العربي ودفع أجور النقل',
  created: { by: 'سلمى الخطيب', at: '2026-03-09T08:14:00Z' },
  posted: { by: 'أحمد ناصر', at: '2026-03-09T14:02:00Z' },
  reversed_by: 'JV-2026-00057',
  lines: [
    { id: 1, account: { code: '1111', name: 'البنك العربي' }, partner: null, cost_center: null, description: 'إيداع نقدي', currency: 'ILS', rate: null, debit: '11200.0000', credit: null, base_debit: '11200.0000', base_credit: null },
    { id: 2, account: { code: '1101', name: 'الصندوق الرئيسي' }, partner: null, cost_center: null, description: 'إيداع نقدي', currency: 'ILS', rate: null, debit: null, credit: '11200.0000', base_debit: null, base_credit: '11200.0000' },
    { id: 3, account: { code: '5304', name: 'مصاريف نقل' }, partner: null, cost_center: 'المعرض', description: 'نقل بضاعة من الميناء', currency: 'USD', rate: '3.71250000', debit: '120.0000', credit: null, base_debit: '445.5000', base_credit: null },
    { id: 4, account: { code: '2101', name: 'الموردون' }, partner: 'شركة الضياء للأدوات الكهربائية', cost_center: null, description: 'نقل بضاعة من الميناء', currency: 'USD', rate: '3.71250000', debit: null, credit: '120.0000', base_debit: null, base_credit: '445.5000' },
  ] satisfies EntryLine[],
  total_debit: '11645.5000' as Money,
  total_credit: '11645.5000' as Money,
};

/** `POST /api/v1/journal-entries/preview` while the draft is still unbalanced. */
export const unbalancedPreview = { total_debit: '11645.5000' as Money, total_credit: '11395.5000' as Money, difference: '250.0000' as Money, balanced: false };

export type AccountNode = {
  id: number;
  code: string;
  name: string;
  level: number;
  is_group: boolean;
  open?: boolean;
  type: 'asset' | 'liability' | 'equity' | 'revenue' | 'expense';
  balance: Money;
  is_active: boolean;
};

/** The chart of accounts as the tree shows it, with two groups open (`GET /api/v1/accounts`). */
export const accountTree: AccountNode[] = [
  { id: 1, code: '1', name: 'الأصول', level: 1, is_group: true, open: true, type: 'asset', balance: '412380.2500', is_active: true },
  { id: 11, code: '11', name: 'الأصول المتداولة', level: 2, is_group: true, open: true, type: 'asset', balance: '186420.2500', is_active: true },
  { id: 1101, code: '1101', name: 'الصندوق الرئيسي', level: 3, is_group: false, type: 'asset', balance: '26900.0000', is_active: true },
  { id: 1111, code: '1111', name: 'البنك العربي', level: 3, is_group: false, type: 'asset', balance: '-80.0000', is_active: true },
  { id: 1121, code: '1121', name: 'العملاء', level: 3, is_group: false, type: 'asset', balance: '159600.2500', is_active: true },
  { id: 1131, code: '1131', name: 'صندوق الفرع القديم', level: 3, is_group: false, type: 'asset', balance: '0.0000', is_active: false },
  { id: 12, code: '12', name: 'الأصول الثابتة', level: 2, is_group: true, type: 'asset', balance: '225960.0000', is_active: true },
  { id: 2, code: '2', name: 'الالتزامات', level: 1, is_group: true, type: 'liability', balance: '48215.0000', is_active: true },
  { id: 3, code: '3', name: 'حقوق الملكية', level: 1, is_group: true, type: 'equity', balance: '350000.0000', is_active: true },
  { id: 4, code: '4', name: 'الإيرادات', level: 1, is_group: true, type: 'revenue', balance: '184250.0000', is_active: true },
  { id: 5, code: '5', name: 'المصروفات', level: 1, is_group: true, type: 'expense', balance: '170084.7500', is_active: true },
];

/** `GET /api/v1/company/settings` (S1-12). */
export const companySettings = {
  name: 'مؤسسة الريان للتجارة',
  legal_name: 'مؤسسة الريان للتجارة العامة م.خ.م',
  tax_number: '562318470',
  country_code: 'PS',
  timezone: 'Asia/Hebron',
  base_currency_code: 'ILS',
  base_currency_locked: true,
  address: 'الخليل، شارع عين سارة، عمارة الصالح ط 2',
  phone: '+970 2 222 8140',
  email: 'info@alrayan.ps',
  numbering: [
    { key: 'journal', prefix: 'JV', next: '00058' },
    { key: 'sales', prefix: 'SI', next: '00043' },
    { key: 'receipt', prefix: 'RV', next: '00019' },
  ],
};

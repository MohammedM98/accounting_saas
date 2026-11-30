import type { Money } from '@/lib/money';

// Placeholder answers for the flow wireframes (PK-00-P4-11), written as the API writes them
// (conventions C2 and C4): amounts are strings with four places and every total is given, so nothing
// is summed on a page. The journal entry, the ledger, the chart, the company and the dashboard
// figures of flows F1, F2 and F6 are the foundations' answers (`foundations.ts`).

export type ItemLine = {
  id: number;
  description: string;
  account: string;
  quantity: string;
  unit_price: Money;
  tax: string;
  tax_amount: Money;
  total: Money;
};

export type InvoiceHead = {
  id: number;
  number: string | null;
  invoice_date: string;
  due_date: string | null;
  partner: string;
  branch: string;
  currency: string;
  items: ItemLine[];
  subtotal: Money;
  tax_total: Money;
  total: Money;
  paid: Money;
  remaining: Money;
};

/** F3: the sales invoice, as a draft (S3-06) and once approved (S3-09). */
export const salesInvoice: InvoiceHead = {
  id: 130,
  number: 'SI-2026-00042',
  invoice_date: '2026-11-27',
  due_date: '2026-12-27',
  partner: 'شركة النور للمقاولات',
  branch: 'الفرع الرئيسي',
  currency: 'ILS',
  items: [
    { id: 1, description: 'كوابل كهربائية 4 ملم', account: '4101 المبيعات', quantity: '120', unit_price: '85.0000', tax: 'VAT16', tax_amount: '1632.0000', total: '11832.0000' },
    { id: 2, description: 'قواطع كهربائية 32 أمبير', account: '4101 المبيعات', quantity: '40', unit_price: '62.5000', tax: 'VAT16', tax_amount: '400.0000', total: '2900.0000' },
    { id: 3, description: 'أجور تركيب', account: '4102 إيرادات الخدمات', quantity: '1', unit_price: '3455.6000', tax: 'VAT16', tax_amount: '552.9000', total: '4008.5000' },
  ],
  subtotal: '16155.6000',
  tax_total: '2584.9000',
  total: '18740.5000',
  paid: '0.0000',
  remaining: '18740.5000',
};

/** F4: the purchase invoice (S3-08, then S3-09). */
export const purchaseInvoice: InvoiceHead = {
  id: 77,
  number: 'PI-2026-00017',
  invoice_date: '2026-11-26',
  due_date: '2026-12-26',
  partner: 'شركة الضياء للأدوات الكهربائية',
  branch: 'الفرع الرئيسي',
  currency: 'ILS',
  items: [
    { id: 1, description: 'لمبات LED 18 واط', account: '5101 المشتريات', quantity: '300', unit_price: '9.7500', tax: 'VAT16', tax_amount: '468.0000', total: '3393.0000' },
    { id: 2, description: 'مفاتيح إنارة', account: '5101 المشتريات', quantity: '150', unit_price: '6.2000', tax: 'VAT16', tax_amount: '148.8000', total: '1078.8000' },
  ],
  subtotal: '3855.0000',
  tax_total: '616.8000',
  total: '4471.8000',
  paid: '0.0000',
  remaining: '4471.8000',
};

/** F5: a paid sales invoice, the return opened from it (S3-11), and the approved return (S3-09). */
export const paidInvoice: InvoiceHead = {
  id: 119,
  number: 'SI-2026-00031',
  invoice_date: '2026-11-03',
  due_date: '2026-11-18',
  partner: 'مطعم بيت جدّي',
  branch: 'الفرع الرئيسي',
  currency: 'ILS',
  items: [
    { id: 1, description: 'طاولة خشب 120 سم', account: '4101 المبيعات', quantity: '4', unit_price: '450.0000', tax: 'VAT16', tax_amount: '288.0000', total: '2088.0000' },
    { id: 2, description: 'كرسي خشب', account: '4101 المبيعات', quantity: '12', unit_price: '75.0000', tax: 'VAT16', tax_amount: '144.0000', total: '1044.0000' },
  ],
  subtotal: '2700.0000',
  tax_total: '432.0000',
  total: '3132.0000',
  paid: '3132.0000',
  remaining: '0.0000',
};

export type ReturnLine = { id: number; description: string; sold: string; returned_before: string; returnable: string; to_return: string | null; unit_price: Money; total: Money | null };

export const salesReturn = {
  id: 140,
  number: 'SR-2026-00003',
  invoice_date: '2026-11-30',
  notes: 'كرسيان وصلا مكسورين',
  items: [
    { id: 1, description: 'طاولة خشب 120 سم', sold: '4', returned_before: '0', returnable: '4', to_return: null, unit_price: '450.0000', total: null },
    { id: 2, description: 'كرسي خشب', sold: '12', returned_before: '0', returnable: '12', to_return: '2', unit_price: '75.0000', total: '174.0000' },
  ] satisfies ReturnLine[],
  subtotal: '150.0000' as Money,
  tax_total: '24.0000' as Money,
  total: '174.0000' as Money,
};

/** The approved return as S3-09 shows it: its returned line, with nothing paid or owed on it. */
export const approvedReturn: InvoiceHead = {
  ...paidInvoice,
  id: salesReturn.id,
  number: salesReturn.number,
  invoice_date: salesReturn.invoice_date,
  due_date: null,
  items: [{ id: 1, description: 'كرسي خشب', account: '4101 المبيعات', quantity: '2', unit_price: '75.0000', tax: 'VAT16', tax_amount: '24.0000', total: '174.0000' }],
  subtotal: salesReturn.subtotal,
  tax_total: salesReturn.tax_total,
  total: salesReturn.total,
  paid: '0.0000',
  remaining: '0.0000',
};

export type Allocation = { id: number; invoice: string; invoice_date: string; remaining: Money; allocated: Money };
export type ChequeLine = { id: number; cheque_number: string; bank_name: string; due_date: string; amount: Money };

/** F3: the receipt voucher against the invoice, paid by one cheque (S3-13, then S3-15). */
export const receiptVoucher = {
  id: 58,
  number: 'RV-2026-00018',
  voucher_date: '2026-11-30',
  partner: salesInvoice.partner,
  method: 'cheque' as const,
  cash_account: '1103 شيكات في الصندوق',
  allocations: [{ id: 1, invoice: 'SI-2026-00042', invoice_date: '2026-11-27', remaining: '18740.5000', allocated: '18740.5000' }] satisfies Allocation[],
  cheques: [{ id: 9, cheque_number: '30018845', bank_name: 'بنك فلسطين', due_date: '2026-12-15', amount: '18740.5000' }] satisfies ChequeLine[],
  total: '18740.5000' as Money,
  posted: { by: 'أحمد ناصر', at: '2026-11-30T09:12:00Z' },
};

/** F4: the payment voucher in cash from the main cash box (S3-14, then S3-15). */
export const paymentVoucher = {
  id: 61,
  number: 'PV-2026-00011',
  voucher_date: '2026-11-30',
  partner: purchaseInvoice.partner,
  cash_account: '1101 الصندوق الرئيسي',
  cash_available: '26900.0000' as Money,
  allocations: [{ id: 1, invoice: 'PI-2026-00017', invoice_date: '2026-11-26', remaining: '4471.8000', allocated: '4471.8000' }] satisfies Allocation[],
  total: '4471.8000' as Money,
  posted: { by: 'أحمد ناصر', at: '2026-11-30T11:40:00Z' },
};

export type ChequeStatus = 'in_hand' | 'deposited' | 'collected' | 'bounced';
export type ChequeEvent = { id: number; event: ChequeStatus; date: string; bank: string | null; entry: string | null; notes: string | null };

/** F3: the incoming cheque (S3-17) and its history up to each state. */
export const cheque = {
  id: 9,
  cheque_number: '30018845',
  partner: salesInvoice.partner,
  bank_name: 'بنك فلسطين',
  drawer_name: 'م. خالد النجار',
  due_date: '2026-12-15',
  amount: '18740.5000' as Money,
  currency: 'ILS',
  deposited_in: 'البنك العربي',
  voucher: receiptVoucher.number,
  history: [
    { id: 1, event: 'in_hand', date: '2026-11-30', bank: null, entry: 'RV-2026-00018', notes: null },
    { id: 2, event: 'deposited', date: '2026-12-01', bank: 'البنك العربي', entry: 'JV-2026-00061', notes: null },
    { id: 3, event: 'collected', date: '2026-12-15', bank: 'البنك العربي', entry: 'JV-2026-00068', notes: null },
    { id: 4, event: 'bounced', date: '2026-12-16', bank: 'البنك العربي', entry: 'JV-2026-00069', notes: 'رصيد غير كافٍ' },
  ] satisfies ChequeEvent[],
};

/** `can_lock` and `can_unlock` are the API's (V-06): the first open period, the last locked one. */
export type PeriodRow = { id: number; number: string; name: string; start_date: string; end_date: string; status: 'open' | 'locked'; drafts_count: string; can_lock: boolean; can_unlock: boolean };

const MONTHS = ['كانون الثاني', 'شباط', 'آذار', 'نيسان', 'أيار', 'حزيران', 'تموز', 'آب', 'أيلول', 'تشرين الأول', 'تشرين الثاني', 'كانون الأول'];
const ENDS = ['31', '28', '31', '30', '31', '30', '31', '31', '30', '31', '30', '31'];

/** `GET /api/v1/fiscal-years/:id` with its 12 periods; `locked` is how many are locked from the first. */
export function fiscalYear(locked: number) {
  return {
    id: 3,
    name: '2026',
    start_date: '2026-01-01',
    end_date: '2026-12-31',
    status: 'open' as const,
    periods: MONTHS.map(
      (name, index): PeriodRow => ({
        id: index + 1,
        number: String(index + 1),
        name: `${name} 2026`,
        start_date: `2026-${String(index + 1).padStart(2, '0')}-01`,
        end_date: `2026-${String(index + 1).padStart(2, '0')}-${ENDS[index]}`,
        status: index < locked ? 'locked' : 'open',
        drafts_count: index === 3 ? '2' : '0',
        can_lock: index === locked,
        can_unlock: index === locked - 1,
      }),
    ),
  };
}

export type TrialRow = { id: number; code: string; name: string; level: number; opening_debit: Money | null; opening_credit: Money | null; period_debit: Money | null; period_credit: Money | null; closing_debit: Money | null; closing_credit: Money | null };

/** S4-03 for March 2026, to the account level, with its totals and the balance state. */
export const trialBalance = {
  rows: [
    { id: 1101, code: '1101', name: 'الصندوق الرئيسي', level: 3, opening_debit: '12500.0000', opening_credit: null, period_debit: '30100.0000', period_credit: '15700.0000', closing_debit: '26900.0000', closing_credit: null },
    { id: 1111, code: '1111', name: 'البنك العربي', level: 3, opening_debit: '42800.0000', opening_credit: null, period_debit: '11200.0000', period_credit: '6300.0000', closing_debit: '47700.0000', closing_credit: null },
    { id: 1102, code: '1102', name: 'ذمم العملاء', level: 3, opening_debit: '131200.2500', opening_credit: null, period_debit: '58000.0000', period_credit: '29600.0000', closing_debit: '159600.2500', closing_credit: null },
    { id: 2101, code: '2101', name: 'ذمم الموردين', level: 3, opening_debit: null, opening_credit: '45310.0000', period_debit: '4500.0000', period_credit: '7405.0000', closing_debit: null, closing_credit: '48215.0000' },
    { id: 3101, code: '3101', name: 'رأس المال', level: 3, opening_debit: null, opening_credit: '150000.0000', period_debit: null, period_credit: null, closing_debit: null, closing_credit: '150000.0000' },
    { id: 4101, code: '4101', name: 'المبيعات', level: 3, opening_debit: null, opening_credit: '0.0000', period_debit: null, period_credit: '50000.0000', closing_debit: null, closing_credit: '50000.0000' },
    { id: 5304, code: '5304', name: 'مصاريف نقل', level: 3, opening_debit: '8809.7500', opening_credit: null, period_debit: '5205.0000', period_credit: null, closing_debit: '14014.7500', closing_credit: null },
  ] satisfies TrialRow[],
  totals: {
    opening_debit: '195310.0000' as Money,
    opening_credit: '195310.0000' as Money,
    period_debit: '109005.0000' as Money,
    period_credit: '109005.0000' as Money,
    closing_debit: '248215.0000' as Money,
    closing_credit: '248215.0000' as Money,
  },
  balanced: true,
};

export type UserRow = { id: number; name: string; email: string; role: string; branch: string; is_active: boolean };

/** F2: the users of the new company (S1-08). */
export const companyUsers: UserRow[] = [
  { id: 1, name: 'سلمى الخطيب', email: 'salma.khatib@alrayan.ps', role: 'المالك', branch: 'الفرع الرئيسي', is_active: true },
  { id: 2, name: 'أحمد ناصر', email: 'ahmad.nasser@alrayan.ps', role: 'محاسب', branch: 'الفرع الرئيسي', is_active: true },
  { id: 3, name: 'ريم عودة', email: 'reem.odeh@alrayan.ps', role: 'مدخل بيانات', branch: 'رام الله', is_active: true },
];

export type ImportRow = { id: number; row: string; account: string; partner: string | null; currency: string; debit: Money | null; credit: Money | null };

/** F2: `POST /api/v1/opening-balance-imports/preview` of a checked file with no error (S5-02, step 2). */
export const importPreview = {
  file: 'opening-balances-2026.xlsx',
  rows_count: '6',
  total_debit: '195310.0000' as Money,
  total_credit: '195310.0000' as Money,
  balanced: true,
  rows: [
    { id: 1, row: '2', account: '1101 الصندوق الرئيسي', partner: null, currency: 'ILS', debit: '12500.0000', credit: null },
    { id: 2, row: '3', account: '1111 البنك العربي', partner: null, currency: 'ILS', debit: '42800.0000', credit: null },
    { id: 3, row: '4', account: '1102 ذمم العملاء', partner: 'شركة النور للمقاولات', currency: 'ILS', debit: '131200.2500', credit: null },
    { id: 4, row: '5', account: '5304 مصاريف نقل', partner: null, currency: 'ILS', debit: '8809.7500', credit: null },
    { id: 5, row: '6', account: '2101 ذمم الموردين', partner: 'شركة الضياء للأدوات الكهربائية', currency: 'ILS', debit: null, credit: '45310.0000' },
    { id: 6, row: '7', account: '3101 رأس المال', partner: null, currency: 'ILS', debit: null, credit: '150000.0000' },
  ] satisfies ImportRow[],
};

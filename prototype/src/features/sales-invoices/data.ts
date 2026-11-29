// Stands in for GET /api/v1/invoices?filter[type]=sales. Every total comes from the server.
export type InvoiceStatus = 'draft' | 'approved' | 'partially_paid' | 'paid' | 'overdue' | 'cancelled';

export type Invoice = {
  id: number;
  number: string | null;
  invoice_date: string;
  due_date: string;
  partner: string;
  total: string;
  paid: string;
  remaining: string;
  status: InvoiceStatus;
};

export const response = {
  meta: { page: 1, per_page: 10, total: 128, currency: 'ILS' },
  stats: {
    count: { value: '128', change: '+12', note: 'عن الشهر الماضي' },
    invoiced: { value: '486320.0000', change: '+8%', note: 'عن الشهر الماضي' },
    collected: { value: '391740.0000', change: '+5%', note: 'عن الشهر الماضي' },
    overdue: { value: '42180.0000', change: '9 فواتير', note: 'تجاوزت تاريخ الاستحقاق' },
  },
  page_totals: { total: '136478.4000', paid: '65798.4000', remaining: '70680.0000' },
  data: [
    { id: 128, number: null, invoice_date: '2027-01-28', due_date: '2027-02-27', partner: 'مؤسسة الريان للمقاولات', total: '18560.0000', paid: '0.0000', remaining: '18560.0000', status: 'draft' },
    { id: 127, number: 'SI-2027-000127', invoice_date: '2027-01-27', due_date: '2027-02-26', partner: 'شركة البيان للتوريدات', total: '34800.0000', paid: '0.0000', remaining: '34800.0000', status: 'approved' },
    { id: 126, number: 'SI-2027-000126', invoice_date: '2027-01-26', due_date: '2027-02-10', partner: 'مطبعة الأمل الحديثة', total: '4292.0000', paid: '4292.0000', remaining: '0.0000', status: 'paid' },
    { id: 125, number: 'SI-2027-000125', invoice_date: '2027-01-24', due_date: '2027-02-23', partner: 'سوبرماركت الجليل', total: '12760.0000', paid: '6000.0000', remaining: '6760.0000', status: 'partially_paid' },
    { id: 124, number: 'SI-2027-000124', invoice_date: '2027-01-22', due_date: '2027-02-21', partner: 'شركة النخبة للأثاث المكتبي', total: '27840.0000', paid: '27840.0000', remaining: '0.0000', status: 'paid' },
    { id: 123, number: 'SI-2027-000123', invoice_date: '2026-12-20', due_date: '2027-01-19', partner: 'مكتب الهدى للمحاماة', total: '3480.0000', paid: '0.0000', remaining: '3480.0000', status: 'overdue' },
    { id: 122, number: 'SI-2027-000122', invoice_date: '2027-01-18', due_date: '2027-02-17', partner: 'صيدلية الشفاء', total: '8932.0000', paid: '8932.0000', remaining: '0.0000', status: 'paid' },
    { id: 121, number: 'SI-2027-000121', invoice_date: '2026-12-15', due_date: '2027-01-14', partner: 'شركة البيان للتوريدات', total: '15080.0000', paid: '8000.0000', remaining: '7080.0000', status: 'overdue' },
    { id: 120, number: 'SI-2027-000120', invoice_date: '2027-01-12', due_date: '2027-02-11', partner: 'مخبز السنابل', total: '2204.4000', paid: '2204.4000', remaining: '0.0000', status: 'paid' },
    { id: 119, number: 'SI-2027-000119', invoice_date: '2027-01-10', due_date: '2027-02-09', partner: 'معرض القدس للسيارات', total: '8530.0000', paid: '8530.0000', remaining: '0.0000', status: 'paid' },
  ] as Invoice[],
};

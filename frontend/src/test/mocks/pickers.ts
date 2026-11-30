import { http, HttpResponse } from 'msw';
import { invoices } from './foundations';

// The endpoints EntityPicker asks on /dev/components (PK-00-P4-17), answered as C4 says: `search`
// finds by code or by name, 25 rows a page, and `GET …/{id}` gives one record. The accounts are the
// final accounts of a seeded chart with the scenario's banks (tests section 6), more than one page.

/** `is_control`: a control account (receivables, payables), which takes a partner on a journal line (S2-06). */
export type PickerAccount = { id: number; code: string; name_ar: string; is_control: boolean };
export type PickerPartner = { id: number; code: string; name: string };

const ACCOUNTS: [string, string][] = [
  ['1101', 'الصندوق الرئيسي'],
  ['1102', 'العملاء'],
  ['1103', 'شيكات في الصندوق'],
  ['1104', 'شيكات برسم التحصيل'],
  ['1105', 'ضريبة المدخلات'],
  ['1106', 'سلف الموظفين'],
  ['1107', 'مصاريف مدفوعة مقدماً'],
  ['1111', 'بنك فلسطين - دولار'],
  ['1112', 'بنك فلسطين - شيكل'],
  ['1201', 'الأثاث والمعدات'],
  ['1202', 'أجهزة الحاسوب'],
  ['1203', 'السيارات'],
  ['2101', 'الموردون'],
  ['2102', 'شيكات مؤجلة الدفع'],
  ['2103', 'ضريبة المخرجات'],
  ['2104', 'رواتب مستحقة'],
  ['3101', 'رأس المال'],
  ['3102', 'جاري الشريك'],
  ['3201', 'الأرباح المحتجزة'],
  ['4101', 'المبيعات'],
  ['4102', 'مردودات المبيعات'],
  ['4201', 'فروقات أسعار الصرف'],
  ['5101', 'المشتريات'],
  ['5102', 'مردودات المشتريات'],
  ['5201', 'الرواتب والأجور'],
  ['5202', 'الإيجار'],
  ['5203', 'الكهرباء والماء'],
  ['5204', 'الاتصالات والإنترنت'],
  ['5205', 'القرطاسية'],
  ['5206', 'الصيانة'],
  ['5301', 'عمولات بنكية'],
  ['5302', 'فروقات التقريب'],
];

export const pickerAccounts: PickerAccount[] = ACCOUNTS.map(([code, name_ar]) => ({
  id: Number(code),
  code,
  name_ar,
  is_control: code === '1102' || code === '2101',
}));

export const pickerPartners: PickerPartner[] = [...new Set(invoices.map((row) => row.partner))].map((name, i) => ({
  id: i + 1,
  code: `C-${String(i + 1).padStart(3, '0')}`,
  name,
}));

/** A list endpoint and its one-record endpoint over `rows`, searching the code and the name fields. */
function pickerEndpoint<R extends { id: number; code: string }>(path: string, rows: R[], name: (row: R) => string) {
  return [
    http.get(`*/api/v1/dev/${path}`, ({ request }) => {
      const q = new URL(request.url).searchParams;
      const search = q.get('search')?.trim() ?? '';
      const page = Math.max(1, Number.parseInt(q.get('page') ?? '', 10) || 1);
      const perPage = Math.min(Number.parseInt(q.get('per_page') ?? '', 10) || 25, 100);
      const found = rows.filter((row) => !search || row.code.startsWith(search) || name(row).includes(search));
      return HttpResponse.json({ data: found.slice((page - 1) * perPage, page * perPage), meta: { page, per_page: perPage, total: found.length } });
    }),
    http.get(`*/api/v1/dev/${path}/:id`, ({ params }) => {
      const row = rows.find((r) => String(r.id) === params.id);
      return row ? HttpResponse.json({ data: row }) : HttpResponse.json({ message: '', code: 'not_found' }, { status: 404 });
    }),
  ];
}

export const pickerHandlers = [
  ...pickerEndpoint('accounts', pickerAccounts, (row) => row.name_ar),
  ...pickerEndpoint('partners', pickerPartners, (row) => row.name),
];

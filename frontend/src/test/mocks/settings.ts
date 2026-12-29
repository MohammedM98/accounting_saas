import { http, HttpResponse } from 'msw';

// `GET /api/v1/settings`, `GET /api/v1/settings/logo` and `GET /api/v1/document-sequences` (screens
// S1-12, part 5), for the settings screen and the company header that `PrintLayout` prints
// (PK-00-P4-19). The logo is a small PNG drawn for the dev pages.

export const settingsAnswer = {
  data: {
    company: {
      name: 'شركة النور للتجارة',
      legal_name: 'شركة النور للتجارة م.خ.م',
      tax_number: '562871234',
      country_code: 'PS',
      base_currency_code: 'ILS',
      timezone: 'Asia/Hebron',
      locale: 'ar',
    },
    settings: {
      company_address: 'رام الله، شارع الإرسال، عمارة الريان، الطابق الثالث',
      company_phone: '022985544',
      company_email: 'info@alnoor.ps',
      logo_url: '/api/v1/settings/logo',
      invoice_footer: 'البضاعة المباعة لا ترد إلا بفاتورة خلال سبعة أيام.',
      default_sales_tax_id: 1,
      default_purchase_tax_id: 1,
      default_branch_id: 1,
      fiscal_year_start_month: 1,
      require_two_factor: false,
    },
    base_currency_locked: true,
  },
};

const LOGO = 'iVBORw0KGgoAAAANSUhEUgAAAIAAAACACAYAAADDPmHLAAAB7ElEQVR42u3dMXLCMBRFUUvDKsgKSU8WEfqwwrAN0lAwGUIMwiD9f25Jg/G7eh9ZwzBNAAAgI2XpN1hvN0e3uY3Dbl+GEUDgYwlRBJ9bhCL43CJU4Y9PSw5F8LnboAo/dxtU4eeWoAo/twRV+LklqG5TbqrVn7sFqvBzS2AEGAFWf+YW0AAawOrP3AIaQAOAACCA+Z/ze4AG0AAgAAgAAoAAIAAIAAKAACAAwrN69ht+f3518+HfPt67vy4NAAKAACAACAACgAAgAAgAAoAAIABaWPVyIUsegLQc9PR6XRoABECgEdDTefwI16UBQAAQAAQAAUAADL4N9CRQA4AASDsCPAnUACAACAACgAAgAFJtAz0J1AAgANKOAE8CNQAIAAKAACAACAACgAAgAAgAAoAAIAAIAAKAACAACAACgAC4n/L7hfV2c3RbYnPY7YsGAAFAAAK4BQRAYlL/fXyv+Pt4EABBR8Az6w0aAATANcqlF5c8D7ALeO2YPD8H0AAggF2AXYAG+G9OIAaXcjUCNMB8WxBr9WsAXBdAC8Re/bMagARxwzcCME8ALRBz9d/UACSIF/7NI4AEscK/6zsACeKEP01/HAfPxc/Ixg3+IbsAbTB2+M0NoA3GDf7hAhBhrOAXE4AQfQcOAMCJH/36pP5zs9rUAAAAAElFTkSuQmCC';

// The seven series of 2026 in the database file's order (PK-03-P3-05), a few numbers already taken.
const TYPES = [
  ['journal_entry', 'JV', 38],
  ['sales_invoice', 'SI', 125],
  ['purchase_invoice', 'PI', 47],
  ['sales_return', 'SR', 3],
  ['purchase_return', 'PR', 1],
  ['receipt_voucher', 'RV', 96],
  ['payment_voucher', 'PV', 71],
] as const;

export const sequencesAnswer = {
  data: TYPES.map(([document_type, prefix, next_number], index) => ({
    id: index + 1,
    document_type,
    series: '2026',
    prefix,
    next_number,
    padding: 5,
    example: `${prefix}-2026-${String(next_number).padStart(5, '0')}`,
  })),
};

/** The seeded tax, the default of sales and purchases (`GET /api/v1/taxes`, S1-12's two pickers). */
export const taxesAnswer = {
  data: [{ id: 1, code: 'VAT16', name: 'ضريبة القيمة المضافة 16%', rate: '16.0000', sales_account: null, purchase_account: null, is_active: true, is_default_sales: true, is_default_purchase: true, in_use: false }],
  meta: { page: 1, per_page: 100, total: 1 },
};

export const settingsHandlers = [
  http.get('*/api/v1/taxes', () => HttpResponse.json(taxesAnswer)),
  http.get('*/api/v1/document-sequences', () => HttpResponse.json(sequencesAnswer)),
  http.get('*/api/v1/settings', () => HttpResponse.json(settingsAnswer)),
  http.get('*/api/v1/settings/logo', () => {
    const bytes = Uint8Array.from(atob(LOGO), (c) => c.charCodeAt(0));
    return new HttpResponse(bytes, { headers: { 'Content-Type': 'image/png' } });
  }),
];

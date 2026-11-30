import { http, HttpResponse } from 'msw';

// `GET /api/v1/settings` and `GET /api/v1/settings/logo` (screens S1-12, part 5), for the company
// header that `PrintLayout` prints (PK-00-P4-19). The logo is a small PNG drawn for the dev pages.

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

export const settingsHandlers = [
  http.get('*/api/v1/settings', () => HttpResponse.json(settingsAnswer)),
  http.get('*/api/v1/settings/logo', () => {
    const bytes = Uint8Array.from(atob(LOGO), (c) => c.charCodeAt(0));
    return new HttpResponse(bytes, { headers: { 'Content-Type': 'image/png' } });
  }),
];

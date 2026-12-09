import { http, HttpResponse } from 'msw';

// The three currencies every company is created with (S1-02), ILS the base, as `GET /api/v1/currencies`
// answers them (PK-04-P3-05, decision 85): the selects of S1-12 and S2-02 read them. A test of S2-03
// mocks its own list.

const currency = (id: number, code: string, name_ar: string, name_en: string, symbol: string, decimal_places: number, is_base = false) => ({
  id,
  code,
  name_ar,
  name_en,
  symbol,
  decimal_places,
  is_base,
  is_active: true,
  latest_rate: is_base ? '1.00000000' : null,
  latest_rate_date: null,
});

export const currenciesAnswer = {
  data: [
    currency(1, 'ILS', 'شيكل', 'Israeli Shekel', '₪', 2, true),
    currency(3, 'JOD', 'دينار أردني', 'Jordanian Dinar', 'د.أ', 3),
    currency(2, 'USD', 'دولار أمريكي', 'US Dollar', '$', 2),
  ],
  meta: { page: 1, per_page: 100, total: 3 },
};

export const currencyHandlers = [http.get('*/api/v1/currencies', () => HttpResponse.json(currenciesAnswer))];

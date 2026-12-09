import { http, HttpResponse } from 'msw';

// `GET /api/v1/fiscal-years` (S2-04 part 5) as the shell's year switch reads it: a new company has no
// year yet, so the switch stays hidden. A test that needs years answers them itself.

export const fiscalYearsAnswer = {
  data: [],
  meta: { page: 1, per_page: 100, total: 0, next_year: { name: '2026', start_date: '2026-01-01', end_date: '2026-12-31' } },
};

export const fiscalYearHandlers = [http.get('*/api/v1/fiscal-years', () => HttpResponse.json(fiscalYearsAnswer))];

import { http, HttpResponse } from 'msw';

// `GET /api/v1/branches` (S1-11 part 5) as the shell's branch switch and S1-09 read it: the active
// branches of a new company, its one default branch. A test that needs others answers them itself.

export const branchesAnswer = {
  data: [{ id: 1, code: 'MAIN', name: 'الفرع الرئيسي', address: null, phone: null, is_default: true, is_active: true }],
  meta: { page: 1, per_page: 100, total: 1 },
};

export const branchHandlers = [http.get('*/api/v1/branches', () => HttpResponse.json(branchesAnswer))];

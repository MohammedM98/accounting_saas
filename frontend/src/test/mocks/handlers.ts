import { http, HttpResponse } from 'msw';
import { branchHandlers } from './branches';
import { currencyHandlers } from './currencies';
import { fiscalYearHandlers } from './fiscal-years';
import { meAnswers, type MeAnswer } from './me';
import { pickerHandlers } from './pickers';
import { settingsHandlers } from './settings';
import { tableHandlers } from './tables';

// The mocked API, for tests and the dev pages only (C6). A test picks a role with `server.use(meHandler('viewer'))`.

export const meHandler = (who: MeAnswer) => http.get('*/api/v1/me', () => HttpResponse.json(meAnswers[who]));

export const handlers = [
  http.get('*/sanctum/csrf-cookie', () => new HttpResponse(null, { status: 204 })),
  meHandler('owner'),
  ...tableHandlers,
  ...pickerHandlers,
  ...settingsHandlers,
  ...branchHandlers,
  ...currencyHandlers,
  ...fiscalYearHandlers,
];

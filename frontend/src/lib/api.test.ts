import { http, HttpResponse } from 'msw';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { server } from '@/test/setup';

// The client keeps whether it holds a CSRF cookie; each test starts with a fresh module.
let api: typeof import('./api');
let calls: string[];

beforeEach(async () => {
  vi.resetModules();
  api = await import('./api');
  calls = [];
  document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/';
  window.history.pushState({}, '', '/');
  server.events.on('request:start', ({ request }) => {
    const url = new URL(request.url);
    calls.push(`${request.method} ${url.pathname}`);
  });
  server.use(
    http.get('*/sanctum/csrf-cookie', () => {
      document.cookie = 'XSRF-TOKEN=token%3D1; path=/';
      return new HttpResponse(null, { status: 204 });
    }),
  );
});

afterEach(() => {
  server.events.removeAllListeners();
  vi.restoreAllMocks();
});

const fail = (status: number, body?: object, headers?: Record<string, string>) =>
  body ? HttpResponse.json(body, { status, headers }) : new HttpResponse('<html>error</html>', { status, headers });

describe('lib/api', () => {
  it('fetches the CSRF cookie before the first write', async () => {
    let token: string | null = null;
    const fetchSpy = vi.spyOn(globalThis, 'fetch');
    server.use(
      http.get('*/api/v1/things', () => HttpResponse.json({ data: [] })),
      http.post('*/api/v1/things', ({ request }) => {
        token = request.headers.get('X-XSRF-TOKEN');
        return HttpResponse.json({ data: { id: 1 } }, { status: 201 });
      }),
    );

    await api.api.get('/api/v1/things');
    expect(calls).toEqual(['GET /api/v1/things']);

    await expect(api.api.post('/api/v1/things', { name: 'x' })).resolves.toEqual({ data: { id: 1 } });
    await api.api.post('/api/v1/things', { name: 'y' });

    expect(calls).toEqual(['GET /api/v1/things', 'GET /sanctum/csrf-cookie', 'POST /api/v1/things', 'POST /api/v1/things']);
    expect(token).toBe('token=1');
    // Cookies go with every call.
    expect(fetchSpy.mock.calls.map(([, init]) => init?.credentials)).toEqual(Array(4).fill('include'));
  });

  it('parses a 422 into errors by field', async () => {
    server.use(
      http.post('*/api/v1/journal-entries', () =>
        fail(422, {
          message: 'راجع الحقول المظللة',
          code: 'validation_failed',
          errors: { entry_date: ['التاريخ مطلوب'], 'lines.0.debit': ['المبلغ غير صحيح'] },
        }),
      ),
    );

    await expect(api.api.post('/api/v1/journal-entries', {})).rejects.toMatchObject({
      status: 422,
      code: 'validation_failed',
      message: 'راجع الحقول المظللة',
      errors: { entry_date: ['التاريخ مطلوب'], 'lines.0.debit': ['المبلغ غير صحيح'] },
    });
  });

  it('retries a 419 once', async () => {
    let attempts = 0;
    server.use(
      http.post('*/api/v1/things', () => {
        attempts += 1;
        return attempts === 1
          ? fail(419, { message: 'انتهت صلاحية الصفحة، أعد تحميلها', code: 'csrf_mismatch' })
          : HttpResponse.json({ data: { id: 2 } }, { status: 201 });
      }),
    );

    await expect(api.api.post('/api/v1/things', {})).resolves.toEqual({ data: { id: 2 } });
    expect(calls).toEqual([
      'GET /sanctum/csrf-cookie',
      'POST /api/v1/things',
      'GET /sanctum/csrf-cookie',
      'POST /api/v1/things',
    ]);
  });

  it('a second 419 is an error, with no third attempt', async () => {
    server.use(http.post('*/api/v1/things', () => fail(419, { message: 'm', code: 'csrf_mismatch' })));

    await expect(api.api.post('/api/v1/things', {})).rejects.toMatchObject({ status: 419, code: 'csrf_mismatch' });
    expect(calls.filter((c) => c.startsWith('POST'))).toHaveLength(2);
  });

  it('sends a 401 to /login with the return path', async () => {
    const go = vi.spyOn(api.navigation, 'go').mockImplementation(() => {});
    window.history.pushState({}, '', '/journal-entries?page=2#top');
    server.use(http.get('*/api/v1/me', () => fail(401, { message: 'سجّل الدخول للمتابعة', code: 'unauthenticated' })));

    await expect(api.api.get('/api/v1/me')).rejects.toMatchObject({ status: 401, code: 'unauthenticated' });
    expect(go).toHaveBeenCalledWith('/login?return=%2Fjournal-entries%3Fpage%3D2%23top');
  });

  it('a download sent with an ended session also goes to /login', async () => {
    const go = vi.spyOn(api.navigation, 'go').mockImplementation(() => {});
    window.history.pushState({}, '', '/accounts');
    server.use(http.get('*/api/v1/accounts/export', () => fail(401, { message: 'سجّل الدخول للمتابعة', code: 'unauthenticated' })));

    await expect(api.api.download('/api/v1/accounts/export?format=xlsx')).rejects.toMatchObject({ status: 401 });
    expect(go).toHaveBeenCalledWith('/login?return=%2Faccounts');
  });

  it.each(['/login?return=%2Fusers', '/register', '/forgot-password', '/reset-password?token=t', '/two-factor'])(
    'a 401 on the public page %s stays there',
    async (page) => {
      const go = vi.spyOn(api.navigation, 'go').mockImplementation(() => {});
      window.history.pushState({}, '', page);
      server.use(http.get('*/api/v1/me', () => fail(401, { message: 'm', code: 'unauthenticated' })));

      await expect(api.api.get('/api/v1/me')).rejects.toMatchObject({ status: 401 });
      expect(go).not.toHaveBeenCalled();
    },
  );

  it('writes sent together share one cookie request', async () => {
    server.use(http.post('*/api/v1/things', () => HttpResponse.json({ data: {} })));

    await Promise.all([api.api.post('/api/v1/things'), api.api.post('/api/v1/things')]);
    expect(calls.filter((c) => c === 'GET /sanctum/csrf-cookie')).toHaveLength(1);
  });

  it('a cookie request that fails is an ApiError, and the next write asks again', async () => {
    server.use(
      http.get('*/sanctum/csrf-cookie', () => HttpResponse.error(), { once: true }),
      http.post('*/api/v1/things', () => HttpResponse.json({ data: {} })),
    );

    await expect(api.api.post('/api/v1/things')).rejects.toMatchObject({ status: 0, code: 'network_error' });
    expect(calls).toEqual(['GET /sanctum/csrf-cookie']);

    server.use(http.get('*/sanctum/csrf-cookie', () => fail(503), { once: true }));
    await expect(api.api.post('/api/v1/things')).rejects.toMatchObject({ status: 503 });

    await expect(api.api.post('/api/v1/things')).resolves.toEqual({ data: {} });
  });

  it('an empty success is undefined, and a success that is not JSON is an unexpected error', async () => {
    server.use(http.post('*/api/v1/things', () => new HttpResponse(null, { status: 200 })));
    await expect(api.api.post('/api/v1/things')).resolves.toBeUndefined();

    server.use(http.get('*/api/v1/x', () => new HttpResponse('<!doctype html>', { status: 200 })));
    await expect(api.api.get('/api/v1/x')).rejects.toMatchObject({ status: 500, code: '' });
  });

  it('sends a 403 two_factor_required to /account/two-factor, never again once there', async () => {
    const go = vi.spyOn(api.navigation, 'go').mockImplementation(() => {});
    server.use(http.get('*/api/v1/users', () => fail(403, { message: 'm', code: 'two_factor_required' })));

    window.history.pushState({}, '', '/users');
    await expect(api.api.get('/api/v1/users')).rejects.toMatchObject({ status: 403, code: 'two_factor_required' });
    expect(go).toHaveBeenCalledWith('/account/two-factor');

    go.mockClear();
    window.history.pushState({}, '', '/account/two-factor');
    await expect(api.api.get('/api/v1/users')).rejects.toMatchObject({ status: 403 });
    expect(go).not.toHaveBeenCalled();
  });

  it.each([
    [403, 'forbidden'],
    [404, 'not_found'],
    [409, 'period_locked'],
    [423, 'company_read_only'],
  ])('parses a %i with its code and no field errors', async (status, code) => {
    const go = vi.spyOn(api.navigation, 'go').mockImplementation(() => {});
    server.use(http.get('*/api/v1/x', () => fail(status, { message: 'نص', code })));

    await expect(api.api.get('/api/v1/x')).rejects.toMatchObject({ status, code, message: 'نص', errors: {} });
    expect(go).not.toHaveBeenCalled();
  });

  it('parses a 429 with its waiting time', async () => {
    server.use(
      http.get('*/api/v1/x', () => fail(429, { message: 'm', code: 'too_many_attempts' }, { 'Retry-After': '30' })),
    );

    await expect(api.api.get('/api/v1/x')).rejects.toMatchObject({ status: 429, code: 'too_many_attempts', retryAfter: 30 });
  });

  it('parses a 500 that is not JSON, and a network failure', async () => {
    server.use(http.get('*/api/v1/x', () => fail(500)));
    await expect(api.api.get('/api/v1/x')).rejects.toMatchObject({ status: 500, code: '', message: '', errors: {} });

    server.use(http.get('*/api/v1/x', () => HttpResponse.error()));
    await expect(api.api.get('/api/v1/x')).rejects.toMatchObject({ status: 0, code: 'network_error', errors: {} });
  });

  it('is an ApiError, which the query client does not retry when it is a 4xx', async () => {
    server.use(http.get('*/api/v1/x', () => fail(404, { message: 'm', code: 'not_found' })));
    const error = await api.api.get('/api/v1/x').catch((e: unknown) => e);
    expect(error).toBeInstanceOf(api.ApiError);
  });
});

describe('refusal', () => {
  it("says the first field's own message, else the server's", () => {
    expect(api.refusal(new api.ApiError(422, 'validation_failed', 'البيانات غير صحيحة', { ids: ['الحد 10,000 صف'], kind: ['آخر'] }))).toBe('الحد 10,000 صف');
    expect(api.refusal(new api.ApiError(409, 'has_history', 'له حركات'))).toBe('له حركات');
    expect(api.refusal(new api.ApiError(422, 'validation_failed', 'البيانات غير صحيحة', { ids: [''] }))).toBe('البيانات غير صحيحة');
  });

  it("says nothing when offline, with no message, or for an error that is not the API's: the screen has its own words", () => {
    expect(api.refusal(new api.ApiError(0, 'network_error', 'x'))).toBeUndefined();
    expect(api.refusal(new api.ApiError(502, '', ''))).toBeUndefined();
    expect(api.refusal(new Error('x'))).toBeUndefined();
    expect(api.refusal(null)).toBeUndefined();
  });
});

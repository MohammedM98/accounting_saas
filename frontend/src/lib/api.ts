// The API client (C4): JSON, the Sanctum cookie session, and the error shape parsed once for every screen.

/** An error answer: `{status, code, message, errors}` from the C4 error body. A network failure is status 0. */
export class ApiError extends Error {
  constructor(
    readonly status: number,
    readonly code: string,
    message: string,
    readonly errors: Record<string, string[]> = {},
    /** Seconds to wait, from `Retry-After` on a 429. */
    readonly retryAfter: number | null = null,
  ) {
    super(message);
    this.name = 'ApiError';
  }
}

/**
 * What a refused action says where no field shows it (a dialog, a toast): the first field's own message, else
 * the server's. None when offline, or when the answer is not the API's JSON (a 502 page): the screen's own words then.
 */
export function refusal(error: unknown): string | undefined {
  if (!(error instanceof ApiError) || error.status === 0) return undefined;
  return Object.values(error.errors)[0]?.[0] || error.message || undefined;
}

/** Full-page moves; a test replaces `go`. */
export const navigation = {
  go: (url: string) => window.location.assign(url),
};

const LOGIN = '/login';
const TWO_FACTOR = '/account/two-factor';
// The public pages of S1-01 to S1-05: a 401 there is an answer, not a reason to leave the page.
const PUBLIC = [LOGIN, '/register', '/forgot-password', '/reset-password', '/two-factor'];

// One cookie request at a time, shared by every write that waits for it; a failed one is tried again later.
let csrf: Promise<void> | null = null;

function fetchCsrfCookie(): Promise<void> {
  csrf ??= send('GET', '/sanctum/csrf-cookie', undefined, false)
    .then(async (response) => {
      if (!response.ok) throw await toError(response);
    })
    .catch((error: unknown) => {
      csrf = null;
      throw error;
    });
  return csrf;
}

// Sanctum puts the token in the XSRF-TOKEN cookie; a fetch must send it back as a header itself.
function xsrfToken(): string | null {
  const cookie = document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='));
  try {
    return cookie ? decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) : null;
  } catch {
    return null; // A broken cookie: the server answers 419 and the retry fetches a new one.
  }
}

async function toError(response: Response): Promise<ApiError> {
  const body = (await response.json().catch(() => null)) as {
    code?: string;
    message?: string;
    errors?: Record<string, string[]>;
  } | null;
  const retryAfter = response.headers.get('Retry-After');
  return new ApiError(
    response.status,
    body?.code ?? '',
    body?.message ?? '',
    body?.errors ?? {},
    retryAfter && /^\d+$/.test(retryAfter) ? Number(retryAfter) : null,
  );
}

async function send(method: string, path: string, body: unknown, write: boolean): Promise<Response> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  // A file goes as multipart (the logo, SB-09): the browser writes its Content-Type with the boundary.
  const multipart = body instanceof FormData;
  if (body !== undefined && !multipart) headers['Content-Type'] = 'application/json';
  if (write) {
    const token = xsrfToken();
    if (token) headers['X-XSRF-TOKEN'] = token;
  }
  try {
    return await fetch(path, {
      method,
      headers,
      credentials: 'include',
      body: body === undefined ? undefined : multipart ? body : JSON.stringify(body),
    });
  } catch {
    throw new ApiError(0, 'network_error', '');
  }
}

/** A refused answer as an ApiError; an ended session goes to the login, a missing second factor to its page. */
async function refused(response: Response): Promise<ApiError> {
  const error = await toError(response);
  const here = window.location;
  if (error.status === 401 && !PUBLIC.includes(here.pathname)) {
    navigation.go(`${LOGIN}?return=${encodeURIComponent(here.pathname + here.search + here.hash)}`);
  } else if (error.status === 403 && error.code === 'two_factor_required' && here.pathname !== TWO_FACTOR) {
    navigation.go(TWO_FACTOR);
  }
  return error;
}

async function request<T>(method: string, path: string, body?: unknown): Promise<T> {
  const write = method !== 'GET';
  const cookie = write ? fetchCsrfCookie() : null;
  await cookie;

  let response = await send(method, path, body, write);
  if (response.status === 419) {
    // The session or its token expired: a new cookie (one for all the writes that met it), then one more try.
    if (csrf === cookie) csrf = null;
    await fetchCsrfCookie();
    response = await send(method, path, body, write);
  }

  if (!response.ok) throw await refused(response);

  const text = await response.text();
  if (!text) return undefined as T;
  try {
    return JSON.parse(text) as T;
  } catch {
    throw new ApiError(500, '', ''); // Not the API's JSON (a page served in its place): an unexpected error.
  }
}

/** The file's name from `Content-Disposition`: the UTF-8 one (an Arabic title) first, then the plain one. */
function fileName(disposition: string): string {
  const utf8 = /filename\*=utf-8''([^;]+)/i.exec(disposition)?.[1];
  if (utf8) {
    try {
      return decodeURIComponent(utf8);
    } catch {
      // A broken name: the plain one below.
    }
  }
  return /filename="?([^";]+)"?/i.exec(disposition)?.[1] ?? 'export';
}

/** Saves a blob URL under a name, through a link in the page while it is clicked (some browsers ignore a detached link). */
function save(url: string, name: string): void {
  const link = document.createElement('a');
  link.href = url;
  link.download = name;
  document.body.append(link);
  link.click();
  link.remove();
}

/** A file the API sends (an export, screens S1 point 2): fetched with the session, then saved under the server's name. */
async function download(path: string): Promise<void> {
  const response = await send('GET', path, undefined, false);
  if (!response.ok) throw await refused(response);
  const url = URL.createObjectURL(await response.blob());
  save(url, fileName(response.headers.get('Content-Disposition') ?? ''));
  // Well after the browser has started saving the file: an early revoke cancels it in some browsers.
  setTimeout(() => URL.revokeObjectURL(url), 60_000);
}

/**
 * A PDF the API sends, opened for printing (a report's "طباعة", screens S2 point 10): fetched with the
 * session, shown in a hidden frame and printed from there; the frame and its file stay until the next print, which the dialog may still be reading.
 */
async function print(path: string): Promise<void> {
  const response = await send('GET', path, undefined, false);
  if (!response.ok) throw await refused(response);
  const url = URL.createObjectURL(await response.blob());
  const before = document.querySelector<HTMLIFrameElement>('iframe[data-print-frame]');
  if (before) {
    URL.revokeObjectURL(before.src);
    before.remove();
  }
  const frame = document.createElement('iframe');
  frame.dataset.printFrame = '';
  frame.setAttribute('aria-hidden', 'true');
  frame.tabIndex = -1;
  frame.style.cssText = 'position:fixed;inset-inline-start:-10000px;width:1px;height:1px;border:0';
  frame.src = url;
  frame.onload = () => {
    try {
      frame.contentWindow?.print();
    } catch {
      // A browser that will not print a PDF from a frame (no click is left to open a tab): the file is saved instead.
      save(url, fileName(response.headers.get('Content-Disposition') ?? ''));
    }
  };
  document.body.append(frame);
}

export const api = {
  download,
  print,
  get: <T>(path: string) => request<T>('GET', path),
  post: <T>(path: string, body?: unknown) => request<T>('POST', path, body),
  put: <T>(path: string, body?: unknown) => request<T>('PUT', path, body),
  delete: <T>(path: string, body?: unknown) => request<T>('DELETE', path, body),
};

// Gate G6 of PK-01, the two limiter rows, on the running backend (the same servers as walk.js): sign-ins
// accepted in one minute for one email and IP, and registrations accepted in one hour for one IP.
// The limiter store is emptied first (`php artisan cache:clear`). Run from the repository root:
//   node docs/design-review/pk-01-g5/g6-limits.js
const { request } = require('playwright');
const { execFileSync } = require('child_process');

const BASE = process.env.BASE || 'http://127.0.0.1:4173';
execFileSync('php', ['artisan', 'cache:clear', '--quiet'], { cwd: `${__dirname}/../../../backend`, env: { ...process.env, DB_DATABASE: 'accounting_e2e' } });

async function client() {
  const api = await request.newContext({ baseURL: BASE, extraHTTPHeaders: { Accept: 'application/json', Referer: `${BASE}/` } });
  await api.get('/sanctum/csrf-cookie');
  return async (url, data) => {
    const token = (await api.storageState()).cookies.find((c) => c.name === 'XSRF-TOKEN')?.value;
    return api.post(url, { data, headers: { 'X-XSRF-TOKEN': decodeURIComponent(token) } });
  };
}

(async () => {
  const post = await client();
  const signIns = [];
  for (let i = 0; i < 6; i += 1) signIns.push((await post('/api/v1/login', { email: 'limit@example.test', password: 'Wrong2026Password' })).status());
  const registrations = [];
  for (let i = 0; i < 6; i += 1) {
    const r = await post('/api/v1/register', {
      company: { name: `شركة الحد ${i}`, base_currency_code: 'ILS' },
      user: { name: 'سامي الخطيب', email: `limit-${i}@example.test`, password: 'Amal2026Trade', password_confirmation: 'Amal2026Trade' },
    });
    registrations.push(`${r.status()}${r.status() === 429 ? ` ${(await r.json()).code} Retry-After ${r.headers()['retry-after']}` : ''}`);
    await post('/api/v1/logout'); // registration signs in; the next one is a guest's again
  }
  const ok1 = signIns.slice(0, 5).every((s) => s === 422) && signIns[5] === 429;
  const ok2 = registrations.slice(0, 5).every((s) => s === '201') && registrations[5].startsWith('429');
  console.log(`${ok1 ? 'PASS' : 'FAIL'} sign-ins in one minute for one email and IP: ${signIns.join(', ')} (five answered, wrong password 422; the sixth 429)`);
  console.log(`${ok2 ? 'PASS' : 'FAIL'} registrations in one hour for one IP: ${registrations.join(', ')}`);
  process.exit(ok1 && ok2 ? 0 : 1);
})();

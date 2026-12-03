// Gate G4 of PK-01 on the running backend (the same servers as walk.js): the three role rows of PK-01.
// A guest gets 401 on every non-public route; the platform owner's /me has company null; a user of a
// suspended company gets 403 company_blocked on every non-public route. Run from the repository root
// after walk.js (the demo company's owner signs in with DEMO_PASSWORD=Demo-Walk-2026):
//   node docs/design-review/pk-01-g5/g4-roles.js
const { request } = require('playwright');
const { execFileSync } = require('child_process');

const BASE = process.env.BASE || 'http://127.0.0.1:4173';
const sql = (query) => execFileSync('mysql', ['-uapp', '-papp', '-N', '-B', 'accounting_e2e', '-e', query], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim();
const ROUTES = [['post', '/api/v1/logout'], ['get', '/api/v1/me'], ['post', '/api/v1/email/verification-notification']];
let failed = 0;
const note = (ok, item, detail) => { if (!ok) failed += 1; console.log(`${ok ? 'PASS' : 'FAIL'} ${item}: ${detail}`); };

/** A browser-like client: the CSRF cookie first, then every call with the XSRF header and a Referer. */
async function client() {
  const api = await request.newContext({ baseURL: BASE, extraHTTPHeaders: { Accept: 'application/json', Referer: `${BASE}/` } });
  await api.get('/sanctum/csrf-cookie');
  const call = async (method, url, data) => {
    const token = (await api.storageState()).cookies.find((c) => c.name === 'XSRF-TOKEN')?.value;
    return api[method](url, { data, headers: token ? { 'X-XSRF-TOKEN': decodeURIComponent(token) } : {} });
  };
  return { api, call };
}

(async () => {
  // Guest.
  const guest = await client();
  for (const [method, url] of ROUTES) {
    const r = await guest.call(method, url);
    note(r.status() === 401 && (await r.json()).code === 'unauthenticated', `guest ${method.toUpperCase()} ${url}`, `${r.status()} ${(await r.json()).code}`);
  }

  // Platform owner (inserted directly, as the tests do: PK-10 adds its command).
  const hash = execFileSync('php', ['-r', 'echo password_hash("Platform-Owner-2026", PASSWORD_BCRYPT, ["cost" => 12]);'], { encoding: 'utf8' });
  sql(`delete from users where email = 'platform@example.test'; insert into users (name, email, password, is_platform_owner, created_at, updated_at) values ('مالك المنصة', 'platform@example.test', '${hash}', 1, now(), now())`);
  const owner = await client();
  const signedIn = await owner.call('post', '/api/v1/login', { email: 'platform@example.test', password: 'Platform-Owner-2026' });
  const me = await owner.call('get', '/api/v1/me');
  const body = await me.json();
  note(signedIn.status() === 200 && me.status() === 200 && body.data.company === null && body.data.user.is_platform_owner === true,
    'platform owner GET /api/v1/me', `sign-in ${signedIn.status()}, /me ${me.status()}, company ${JSON.stringify(body.data.company)}, is_platform_owner ${body.data.user.is_platform_owner}`);

  // A user of a suspended company, once per route: signed in while active, then the company is suspended.
  const tenant = sql("select tenant_id from users where email = 'owner@demo.test'");
  for (const [method, url] of ROUTES) {
    sql(`update tenants set status = 'active' where id = ${tenant}`);
    const user = await client();
    const login = await user.call('post', '/api/v1/login', { email: 'owner@demo.test', password: 'Demo-Walk-2026' });
    sql(`update tenants set status = 'suspended' where id = ${tenant}`);
    const r = await user.call(method, url);
    const after = await user.call('get', '/api/v1/me');
    note(login.status() === 200 && r.status() === 403 && (await r.json()).code === 'company_blocked' && after.status() === 401,
      `suspended company ${method.toUpperCase()} ${url}`, `sign-in ${login.status()}, then ${r.status()} ${(await r.json()).code}, session ended (next /me ${after.status()})`);
  }
  const blocked = await (await client()).call('post', '/api/v1/login', { email: 'owner@demo.test', password: 'Demo-Walk-2026' });
  note(blocked.status() === 403 && (await blocked.json()).code === 'company_blocked', 'suspended company POST /api/v1/login', `${blocked.status()} ${(await blocked.json()).code}`);
  sql(`update tenants set status = 'active' where id = ${tenant}`);
  sql("delete from users where email = 'platform@example.test'");

  console.log(failed ? `${failed} FAILED` : 'ALL PASSED');
  process.exit(failed ? 1 : 0);
})();

// Gate G5 of PK-01 (docs/packages/PK-01.md section 4): flow F1 and the first step of F2 on the real
// backend, at 1440 and then 390, as a person would, with gate G6's numbers read from MySQL on the way.
// Needs: the backend on 127.0.0.1:8000 (`php artisan serve`, DB_DATABASE=accounting_e2e, log mailer,
// redis queue) and the built frontend's preview on 127.0.0.1:4173. Run from the repository root:
//   node docs/design-review/pk-01-g5/walk.js
// Writes <OUT>/<width>/NN-name.png (device scale 2) and result.json; prints one line per check.
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs');

const BASE = process.env.BASE || 'http://127.0.0.1:4173';
const OUT = process.env.OUT || __dirname;
const BACKEND = `${__dirname}/../../../backend`;
const ENV = { ...process.env, DB_DATABASE: 'accounting_e2e' };
const PASSWORD = 'Amal2026Trade';
const results = [];
const note = (width, item, ok, detail) => {
  results.push({ width, item, ok, detail });
  console.log(`${ok ? 'PASS' : 'FAIL'} [${width}] ${item}: ${detail}`);
};
const sql = (query) => execFileSync('mysql', ['-uapp', '-papp', '-N', '-B', 'accounting_e2e', '-e', query], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim();
const artisan = (...args) => execFileSync('php', ['artisan', ...args], { cwd: BACKEND, env: ENV, encoding: 'utf8' });
const wait = (ms) => new Promise((r) => setTimeout(r, ms));

async function walk(width) {
  const phone = width === 390;
  const browser = await chromium.launch();
  const options = { viewport: { width, height: phone ? 844 : 900 }, isMobile: phone, hasTouch: phone, deviceScaleFactor: 2, locale: 'ar', timezoneId: 'Asia/Hebron' };
  const context = await browser.newContext(options);
  const page = await context.newPage();
  const problems = [];
  page.on('pageerror', (e) => problems.push(`pageerror ${e.message}`));
  fs.mkdirSync(`${OUT}/${width}`, { recursive: true });
  let n = 0;
  const shot = (name) => page.screenshot({ path: `${OUT}/${width}/${String(++n).padStart(2, '0')}-${name}.png`, fullPage: true });
  const field = (name) => page.getByRole('textbox', { name, exact: true });
  const noScroll = async () => (await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)) <= 0;
  const email = `g5-${width}@example.test`;
  const signIn = async (password) => {
    await field('البريد الإلكتروني').fill(email);
    await field('كلمة المرور').fill(password);
    await page.getByRole('button', { name: 'دخول', exact: true }).click();
  };
  const signOut = async () => {
    await page.getByRole('button', { name: /سامي الخطيب/ }).click();
    await page.getByRole('menuitem', { name: 'تسجيل الخروج' }).click();
    await page.getByRole('heading', { name: 'تسجيل الدخول' }).waitFor();
  };

  // 1. /register, filled as the gate says, base currency ILS.
  await page.goto(`${BASE}/register`);
  await page.getByRole('heading', { name: 'تسجيل شركة جديدة' }).waitFor();
  await shot('register');
  await field('اسم الشركة التجاري').fill('شركة الأمل للتجارة');
  await field('اسم المالك').fill('سامي الخطيب');
  await field('البريد الإلكتروني').fill(email);
  await field('كلمة المرور').fill(PASSWORD);
  await field('تأكيد كلمة المرور').fill(PASSWORD);
  const currency = await page.getByRole('combobox').first().textContent();
  await shot('register-filled');
  await page.getByRole('button', { name: 'إنشاء الشركة' }).click();
  note(width, '1 register', /ILS|شيكل/.test(currency ?? '') && (await noScroll()), `base currency shown "${currency?.trim()}", no horizontal scroll`);

  // 2. The shell with the toast and the email banner; the verification email arrives; its link removes the banner.
  const toast = await page.getByText('تم إنشاء الشركة').first().isVisible().catch(() => false) || (await page.getByText('تم إنشاء الشركة').first().waitFor({ timeout: 5000 }).then(() => true).catch(() => false));
  const banner = await page.getByText('لم يُؤكَّد بريدك الإلكتروني بعد').waitFor({ timeout: 5000 }).then(() => true).catch(() => false);
  await shot('shell-registered');
  note(width, '2 shell after registering', toast && banner, `toast "تم إنشاء الشركة" ${toast}, unverified banner ${banner}`);
  const userId = sql(`select id from users where email = '${email}'`);
  artisan('queue:work', '--stop-when-empty', '--quiet');
  const log = fs.readFileSync(`${BACKEND}/storage/logs/laravel.log`, 'utf8').replace(/=\r?\n/g, '').replace(/=3D/g, '=');
  const links = [...log.matchAll(/https?:\/\/[^\s"'<>]*\/email\/verify\/(\d+)\/[^\s"'<>]+/g)].filter((m) => m[1] === userId);
  const link = links.at(-1)?.[0].replace(/&amp;/g, '&');
  note(width, '2 verification email', Boolean(link), link ? `sent through the queue to ${email}; link ${link.split('?')[0]}` : 'no link found in the log mailer');
  if (link) {
    await page.goto(link);
    await page.waitForLoadState('networkidle').catch(() => {});
    await page.waitForTimeout(800);
    const gone = !(await page.getByText('لم يُؤكَّد بريدك الإلكتروني بعد').isVisible());
    const verified = sql(`select email_verified_at is not null from users where id = ${userId}`) === '1';
    await shot('verified');
    note(width, '2 link opened', gone && verified, `landed on ${new URL(page.url()).pathname}${new URL(page.url()).search}, banner gone ${gone}, email_verified_at set ${verified}`);
  }

  // 3. Sign out from the user menu: S1-01.
  await signOut();
  await shot('login');
  note(width, '3 sign-out', page.url().includes('/login') && (await noScroll()), `on ${new URL(page.url()).pathname}`);

  // 4. A wrong password: the message beside the email, the email kept, the password cleared.
  await signIn('Wrong2026Password');
  await page.getByText('البريد أو كلمة المرور غير صحيحة').waitFor();
  const kept = await field('البريد الإلكتروني').inputValue();
  const cleared = await field('كلمة المرور').inputValue();
  const invalid = await field('البريد الإلكتروني').getAttribute('aria-invalid');
  await shot('wrong-password');
  note(width, '4 wrong password', kept === email && cleared === '' && invalid === 'true', `email kept ${kept === email}, password cleared ${cleared === ''}, email aria-invalid ${invalid}; password field named "كلمة المرور" alone`);

  // 5. The right password: the shell.
  await signIn(PASSWORD);
  await page.getByRole('button', { name: /سامي الخطيب/ }).waitFor();
  await shot('signed-in');
  note(width, '5 right password', !page.url().includes('/login'), `on ${new URL(page.url()).pathname}`);

  // 6. Sign out; five wrong passwords; then the right one. The per-minute limiter (5 tries a minute per
  // email and IP) would answer the sixth try first, so the limiter's count of steps 4 and 5 is cleared
  // before, and the right password waits until the minute of the five has passed.
  await signOut();
  artisan('cache:clear', '--quiet');
  for (let i = 0; i < 5; i += 1) {
    await signIn(`Wrong2026Password${i}`);
    await page.getByText('البريد أو كلمة المرور غير صحيحة').waitFor();
  }
  const [count, lockedUntil, fifth] = sql(`select failed_login_count, locked_until, now() from users where id = ${userId}`).split('\t');
  await wait(61_000);
  await signIn(PASSWORD);
  const locked = await page.getByText(/تم إيقاف الدخول مؤقتاً/).waitFor({ timeout: 10_000 }).then(() => true).catch(() => false);
  await shot('locked');
  const lockMinutes = (new Date(`${lockedUntil}Z`) - new Date(`${fifth}Z`)) / 60000;
  note(width, '6 lockout', locked, `"تم إيقاف الدخول مؤقتاً" shown ${locked}: ${(await page.getByText(/تم إيقاف الدخول مؤقتاً/).textContent().catch(() => ''))?.trim()}`);
  note(width, 'G6 failed_login_count', count === '5' && Math.abs(lockMinutes - 15) < 0.1, `failed_login_count ${count}, locked_until ${lockedUntil} UTC = the fifth failure (${fifth}) + ${lockMinutes.toFixed(2)} minutes`);

  // 7. A second browser registers another company; the two companies' rows carry different tenant_id values.
  const other = await browser.newContext(options);
  const second = await other.newPage();
  await second.goto(`${BASE}/register`);
  await second.getByRole('textbox', { name: 'اسم الشركة التجاري', exact: true }).fill('شركة الأمل للتجارة');
  await second.getByRole('textbox', { name: 'اسم المالك', exact: true }).fill('سامي الخطيب');
  await second.getByRole('textbox', { name: 'البريد الإلكتروني', exact: true }).fill(`g5-${width}-second@example.test`);
  await second.getByRole('textbox', { name: 'كلمة المرور', exact: true }).fill(PASSWORD);
  await second.getByRole('textbox', { name: 'تأكيد كلمة المرور', exact: true }).fill(PASSWORD);
  await second.getByRole('button', { name: 'إنشاء الشركة' }).click();
  await second.getByText('لم يُؤكَّد بريدك الإلكتروني بعد').waitFor();
  await second.screenshot({ path: `${OUT}/${width}/${String(++n).padStart(2, '0')}-second-company.png`, fullPage: true });
  const tenants = sql(`select u.email, u.tenant_id, (select count(*) from currencies c where c.tenant_id = u.tenant_id), (select count(*) from branches b where b.tenant_id = u.tenant_id) from users u where u.email in ('${email}', 'g5-${width}-second@example.test') order by u.id`);
  const ids = tenants.split('\n').map((l) => l.split('\t')[1]);
  note(width, '7 two companies', ids.length === 2 && ids[0] !== ids[1], `tenant_id ${ids.join(' and ')} (email, tenant, currencies, branches: ${tenants.replace(/\t/g, ' ').replace(/\n/g, '; ')})`);
  await other.close();

  // G6: the currencies and the branch of the first company.
  const currencies = sql(`select code, is_base, decimal_places from currencies c join users u on u.tenant_id = c.tenant_id where u.id = ${userId} order by c.id`);
  const branches = sql(`select count(*), max(is_default), max(default_marker) from branches b join users u on u.tenant_id = b.tenant_id where u.id = ${userId}`);
  note(width, 'G6 currencies', currencies === 'ILS\t1\t2\nUSD\t0\t2\nJOD\t0\t3', currencies.replace(/\t/g, ' ').replace(/\n/g, '; '));
  note(width, 'G6 branches', branches === '1\t1\t1', `rows, is_default, default_marker: ${branches.replace(/\t/g, ' ')}`);
  note(width, 'no script error', problems.length === 0, problems.join(' | ') || 'none');
  await browser.close();
}

(async () => {
  for (const width of [1440, 390]) await walk(width);
  fs.writeFileSync(`${OUT}/result.json`, `${JSON.stringify(results, null, 2)}\n`);
  const failed = results.filter((r) => !r.ok).length;
  console.log(failed ? `${failed} FAILED` : 'ALL PASSED');
  process.exit(failed ? 1 : 0);
})();

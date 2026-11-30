// Gate G5 (and G4) of PK-00: a walk through the built frontend served by the real nginx.conf, at
// 1440 and 390, as a person would. Writes shots/<width>/NN-name.png and result.json.
const { chromium } = require('playwright');
const fs = require('fs');
const BASE = process.env.BASE || 'http://127.0.0.1:8090';
const OUT = process.env.OUT || __dirname + '/shots';
const expected = require('./expected-nav.json');
const results = [];
const note = (width, item, ok, detail) => { results.push({ width, item, ok, detail }); console.log(`${ok ? 'PASS' : 'FAIL'} [${width}] ${item}: ${detail}`); };

function me(key, name_ar, abilities, extra = {}) {
  return { data: { user: { id: 1, name: name_ar, email: `${key}@example.test`, phone: null, branch_id: null, is_owner: key === 'owner', is_platform_owner: false,
    email_verified_at: '2026-11-01T08:00:00.000000Z', two_factor_enabled: false, role: { key, name_ar } }, abilities,
    company: { id: 1, name: 'شركة النور للتجارة', base_currency_code: 'ILS', timezone: 'Asia/Hebron', status: 'active' },
    subscription: null, read_only: false, require_two_factor: false, ...extra } };
}
const platformOwner = { data: { user: { id: 100, name: 'مالك المنصة', email: 'p@example.test', phone: null, branch_id: null, is_owner: false, is_platform_owner: true,
  email_verified_at: '2026-01-01T08:00:00.000000Z', two_factor_enabled: true, role: null }, abilities: [], company: null, subscription: null, read_only: false, require_two_factor: false } };
const names = { owner: 'مالك', accountant: 'محاسب', data_entry: 'مدخل بيانات', viewer: 'مشاهد' };

// The action of each step that leads to the next page (plan B11, e2e/flows.spec.ts); null ends the flow.
const flowNext = {
  f1: ['تسجيل الدخول', 'تحقق', null],
  f2: ['إنشاء الشركة', 'الخطوة التالية: شجرة الحسابات', 'الخطوة التالية: السنة المالية', 'الخطوة التالية: المستخدمون', 'الخطوة التالية: استيراد الأرصدة الافتتاحية', null],
  f3: ['اعتماد', 'تسجيل سند قبض', 'ترحيل', 'شيك 30018845', 'إيداع', 'تحصيل', null],
  f4: ['اعتماد', 'تسجيل سند صرف', 'ترحيل', null],
  f5: ['إنشاء مرتجع', 'اعتماد', null],
  f6: ['ترحيل', '1101 الصندوق الرئيسي', 'ميزان المراجعة', 'إقفال الفترة', null],
};
const flows = Object.fromEntries(Object.entries(flowNext).map(([k, v]) => [k, v.length]));

async function run(width) {
  const phone = width === 390;
  const browser = await chromium.launch();
  const context = await browser.newContext({ viewport: { width, height: phone ? 844 : 900 }, isMobile: phone, hasTouch: phone, locale: 'ar', timezoneId: 'Asia/Hebron' });
  const page = await context.newPage();
  const problems = [];
  page.on('console', (m) => { if (m.type() === 'error') problems.push(`${page.url()} console: ${m.text().slice(0, 160)}`); });
  page.on('pageerror', (e) => problems.push(`${page.url()} pageerror: ${e.message}`));
  await page.addInitScript(() => document.addEventListener('securitypolicyviolation', (e) => console.error(`CSP refused ${e.violatedDirective} ${e.blockedURI}`)));
  fs.mkdirSync(`${OUT}/${width}`, { recursive: true });
  let n = 0;
  const shot = (name, full = true) => page.screenshot({ path: `${OUT}/${width}/${String(++n).padStart(2, '0')}-${name}.png`, fullPage: full });
  const settle = () => page.waitForLoadState('networkidle', { timeout: 5000 }).catch(() => {}).then(() => page.waitForTimeout(600));
  const route = async (answer) => { await page.unrouteAll(); await page.route('**/api/v1/me', (r) => (answer === 'offline' ? r.abort('internetdisconnected') : r.fulfill({ json: answer }))); };

  // 1. /dev/style: accent and typeface; no letter spacing on Arabic text.
  await page.goto(`${BASE}/dev/style`); await settle();
  const style = await page.evaluate(() => {
    const cs = getComputedStyle(document.documentElement);
    const arabic = /[؀-ۿ]/;
    const spaced = [];
    let count = 0;
    for (const el of document.querySelectorAll('body *')) {
      const own = [...el.childNodes].some((c) => c.nodeType === 3 && arabic.test(c.textContent));
      if (!own) continue;
      count++;
      const ls = getComputedStyle(el).letterSpacing;
      if (ls !== 'normal' && parseFloat(ls) !== 0) spaced.push(`${el.tagName}:${ls}:${el.textContent.trim().slice(0, 20)}`);
    }
    return { primary: cs.getPropertyValue('--color-primary-base').trim(), font: getComputedStyle(document.body).fontFamily, count, spaced };
  });
  note(width, '1 style', style.spaced.length === 0 && /IBM Plex Sans Arabic/.test(style.font),
    `accent --color-primary-base=${style.primary}; body font: ${style.font}; ${style.count} Arabic text elements, letter-spaced: ${style.spaced.length ? style.spaced.join(' | ') : 'none'}`);
  await shot('style');

  // 2. /dev/ui light and dark.
  const uiFiles = fs.readdirSync(__dirname + '/../../../frontend/src/components/ui').filter((f) => f.endsWith('.tsx') && !f.includes('.test.')).map((f) => f.replace('.tsx', ''));
  for (const theme of ['light', 'dark']) {
    await page.goto(`${BASE}/dev/ui?theme=${theme}`); await settle();
    const shown = await page.$$eval('h2', (h) => h.map((x) => x.textContent.trim()));
    const missing = uiFiles.filter((f) => !shown.includes(f));
    const htmlClass = await page.evaluate(() => document.documentElement.className);
    note(width, `2 ui ${theme}`, missing.length === 0, `${shown.length} component sections for ${uiFiles.length} files in components/ui; missing: ${missing.join(', ') || 'none'}; <html class="${htmlClass}">`);
    await shot(`ui-${theme}`);
  }
  await page.goto(`${BASE}/dev/ui?theme=light`); await settle();

  // 3. /dev/components: the 14 shared components with their states.
  await page.goto(`${BASE}/dev/components`); await settle();
  const shared = await page.$$eval('section[aria-labelledby^="shared-"]', (s) => s.map((x) => ({ name: x.querySelector('h2')?.textContent.trim(), examples: x.querySelectorAll(':scope > div, :scope > section').length })));
  note(width, '3 components', shared.length === 14, `${shared.length} sections: ${shared.map((s) => s.name).join(', ')}`);
  await shot('components');

  // 4. The six flows, clicked from the first page to the last.
  for (const [flow, steps] of Object.entries(flows)) {
    await page.goto(`${BASE}/dev/flows/${flow}`); await settle();
    const seen = [];
    for (let i = 0; i < steps; i++) {
      seen.push((await page.locator('[aria-current="step"]').innerText()).replace(/\s+/g, ' '));
      const next = flowNext[flow][i];
      if (!next) break;
      const before = page.url();
      await page.getByRole('main').getByRole('link', { name: next, exact: true }).click(); await settle();
      if (page.url() === before) { seen.push('did not move'); break; }
    }
    await shot(`flow-${flow}-end`);
    note(width, `4 flow ${flow}`, seen.length === steps && !seen.some((s) => /no next|did not move/.test(s)), seen.join(' → '));
  }

  const measure = () => page.evaluate(() => {
      const cols = {};
      for (const cell of document.querySelectorAll('main td, main [role="cell"], main dd')) {
        const t = cell.textContent.trim();
        if (!/^-?[\d,]+\.\d+$/.test(t)) continue;
        const walker = document.createTreeWalker(cell, NodeFilter.SHOW_TEXT);
        let node; let dot = null;
        while ((node = walker.nextNode())) { const k = node.textContent.indexOf('.'); if (k >= 0) { const rg = document.createRange(); rg.setStart(node, k); rg.setEnd(node, k + 1); dot = rg.getBoundingClientRect().left; break; } }
        const table = cell.closest('table'); const key = table ? `${[...document.querySelectorAll('table')].indexOf(table)}:${cell.cellIndex}` : 'dl';
        const box = cell.getBoundingClientRect(); const inner = cell.firstElementChild?.getBoundingClientRect() ?? box;
        (cols[key] ??= []).push({ t, dot, gap: Math.round(box.right - inner.right), dir: getComputedStyle(cell.firstElementChild ?? cell).direction, tab: getComputedStyle(cell.firstElementChild ?? cell).fontVariantNumeric, align: getComputedStyle(cell).textAlign });
      }
      return Object.entries(cols).filter(([k]) => k !== 'dl').map(([k, v]) => ({ col: k, n: v.length, spread: Math.round((Math.max(...v.map((x) => x.dot)) - Math.min(...v.map((x) => x.dot))) * 10) / 10, ltr: v.every((x) => x.dir === 'ltr'), right: v.every((x) => x.gap <= 13), tabular: v.every((x) => /tabular/.test(x.tab)), sample: v.slice(0, 3).map((x) => x.t) }));
    });
  // 5. F6: amounts flush right, decimal points in one column, on each page of the flow.
  const align = [];
  for (let i = 0; i < flows.f6; i++) {
    if (i === 0) { await page.goto(`${BASE}/dev/flows/f6`); await settle(); }
    const r = await measure();
    const step = (await page.locator('[aria-current="step"]').innerText()).replace(/\s+/g, ' ');
    align.push({ step, cols: r });
    if (i === 0) await shot('f6-first-amounts', true);
    const next = flowNext.f6[i];
    if (next) { await page.getByRole('main').getByRole('link', { name: next, exact: true }).click(); await settle(); }
  }
  // The journal entry list itself is not a step of F6: the list foundation and DataTable's examples hold the lists.
  for (const path of ['/dev/foundations/list', '/dev/components']) {
    await page.goto(`${BASE}${path}`); await settle();
    align.push({ step: path, cols: await measure() });
  }
  await page.goto(`${BASE}/dev/foundations/list`); await settle(); await shot('list-amounts', true);
  const cols = align.flatMap((a) => a.cols.filter((c) => c.n > 1));
  note(width, '5 f6 amounts', cols.length > 0 && cols.every((c) => c.spread <= 1.5 && c.ltr && c.tabular && c.right),
    align.map((a) => `${a.step}: ${a.cols.map((c) => `col ${c.col} n=${c.n} dot spread ${c.spread}px flush-right=${c.right} ltr=${c.ltr} tabular=${c.tabular} [${c.sample.join(' ')}]`).join('; ') || 'no amount column'}`).join(' || '));

  // 6 and G4: each mocked user; the sidebar against S1-06 part 1 and C5.
  const openNav = async () => {
    const toggle = page.getByRole('button', { name: 'فتح القائمة' });
    if (await toggle.isVisible()) { await toggle.click(); await page.waitForTimeout(400); }
    return page.getByRole('navigation', { name: 'القائمة الرئيسية' });
  };
  const roleAnswers = { ...Object.fromEntries(Object.keys(expected).map((k) => [k, me(k, names[k], expected[k].abilities)])), platform_owner: platformOwner };
  const expectedNav = { ...expected, platform_owner: { home: '/platform', sections: [], items: ['نظرة عامة', 'الشركات', 'الباقات'] } };
  for (const who of ['owner', 'accountant', 'data_entry', 'viewer', 'platform_owner']) {
    await route(roleAnswers[who]);
    await page.goto(`${BASE}/`); await settle();
    const nav = await openNav();
    const sections = await nav.getByRole('heading', { level: 2 }).allInnerTexts();
    const items = await nav.getByRole('link').allInnerTexts();
    const path = new URL(page.url()).pathname;
    const e = expectedNav[who];
    const ok = path === e.home && JSON.stringify(sections) === JSON.stringify(e.sections) && JSON.stringify(items.map((s) => s.trim())) === JSON.stringify(e.items);
    note(width, `G4 ${who}`, ok, `home ${path} (expected ${e.home}); sections ${sections.length}/${e.sections.length}; items ${items.length}/${e.items.length}${ok ? '' : ` got ${JSON.stringify(items)} expected ${JSON.stringify(e.items)}`}`);
    if (who === 'data_entry') { note(width, '6 data entry', ok && !items.includes('الصناديق والحسابات البنكية'), `sections: ${sections.join('، ')}`); await shot('data-entry-sidebar', false); }
    await page.keyboard.press('Escape');
  }

  // 7. /xyz: the 404 page, then "الصفحة الرئيسية".
  await route(roleAnswers.owner);
  await page.goto(`${BASE}/xyz`); await settle();
  const h404 = await page.getByRole('heading', { level: 1 }).innerText();
  await shot('404', false);
  await page.getByRole('button', { name: 'الصفحة الرئيسية' }).or(page.getByRole('link', { name: 'الصفحة الرئيسية' })).first().click(); await settle();
  note(width, '7 404', h404 === 'الصفحة غير موجودة' && new URL(page.url()).pathname === '/dashboard', `heading "${h404}", after the button: ${new URL(page.url()).pathname}`);

  // 8. Network off in the browser, reload; back on, "إعادة المحاولة".
  await page.goto(`${BASE}/dashboard`); await settle();
  await context.setOffline(true);
  let reload = 'reloaded';
  try { await page.reload({ timeout: 10000 }); } catch (e) { reload = `reload failed: ${e.message.split('\n')[0]}`; }
  await shot('offline-browser-reload', false);
  await context.setOffline(false);
  // The browser's own reload cannot reach index.html either; the app's offline page is what shows
  // when the app is loaded and the API cannot be reached: the network goes off for the API alone.
  await route('offline');
  await page.goto(`${BASE}/dashboard`);
  const offline = page.getByRole('heading', { name: 'لا يوجد اتصال بالإنترنت' });
  await offline.waitFor({ timeout: 15000 });
  await shot('offline', false);
  await route(roleAnswers.owner);
  await page.getByRole('button', { name: 'إعادة المحاولة' }).click(); await settle();
  const after = await page.getByRole('heading', { level: 1 }).innerText();
  note(width, '8 offline', after === 'لوحة التحكم', `${reload}; the app's offline page showed with the API cut off; after "إعادة المحاولة": "${after}"`);

  // 9. Phone: the drawer, an item, Escape.
  if (phone) {
    await page.goto(`${BASE}/dashboard`); await settle();
    await page.getByRole('button', { name: 'فتح القائمة' }).click(); await page.waitForTimeout(500);
    await shot('drawer-open', false);
    await page.getByRole('dialog').getByRole('link', { name: 'القيود اليومية' }).click(); await settle();
    const afterItem = new URL(page.url()).pathname; const closedByItem = (await page.getByRole('dialog').count()) === 0;
    await page.getByRole('button', { name: 'فتح القائمة' }).click(); await page.waitForTimeout(500);
    const opened = await page.getByRole('dialog').isVisible();
    await page.keyboard.press('Escape'); await page.waitForTimeout(500);
    const closed = (await page.getByRole('dialog').count()) === 0;
    const focus = await page.evaluate(() => document.activeElement?.getAttribute('aria-label'));
    note(width, '9 drawer', afterItem === '/journal-entries' && opened && closed, `item → ${afterItem} (drawer closed by the item: ${closedByItem}); reopened: ${opened}; Escape closed it: ${closed}; focus back on: ${focus}`);
  }
  note(width, 'console and CSP', problems.filter((p) => !/502|Failed to load resource/.test(p)).length === 0, problems.length ? problems.join(' | ') : 'none');
  await browser.close();
}

(async () => {
  for (const w of [1440, 390]) await run(w);
  fs.writeFileSync(__dirname + '/result.json', JSON.stringify(results, null, 1));
  process.exit(results.every((r) => r.ok) ? 0 : 1);
})();

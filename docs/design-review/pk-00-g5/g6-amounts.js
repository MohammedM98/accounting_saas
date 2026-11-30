// Gate G6 of PK-00 on screen: 1250.0000 ILS and 1.0005 JOD fed to the DataTable examples of /dev/components through their mocked API.
const { chromium } = require('playwright');
const BASE = process.env.BASE || 'http://127.0.0.1:8090';
(async () => {
  const b = await chromium.launch(); const p = await b.newPage({ viewport: { width: 1440, height: 900 }, locale: 'ar' });
  await p.addInitScript(() => {
    const f = window.fetch.bind(window);
    window.fetch = async (input, init) => {
      const r = await f(input, init);
      const url = new URL(input instanceof Request ? input.url : String(input), location.href);
      if (!url.pathname.startsWith('/api/v1/dev/')) return r;
      const body = await r.json();
      if (body.data?.[1]) { body.data[0].total = '1250.0000'; body.data[0].currency = { code: 'ILS', decimal_places: 2 }; body.data[1].total = '1.0005'; body.data[1].currency = { code: 'JOD', decimal_places: 3 }; }
      return new Response(JSON.stringify(body), { status: r.status, headers: r.headers });
    };
  });
  await p.goto(`${BASE}/dev/components`); await p.waitForTimeout(3000);
  const found = await p.evaluate(() => [...document.querySelectorAll('table')].map((t) => ({ caption: t.querySelector('caption')?.textContent?.trim() ?? t.getAttribute('aria-label'), rows: [...t.querySelectorAll('tbody tr')].slice(0, 2).map((r) => [...r.querySelectorAll('td')].map((c) => c.innerText.trim()).join(' | ')) })));
  for (const t of found) console.log(t.caption, JSON.stringify(t.rows));
  const perRow = p.locator('table').filter({ hasText: '1.001' }).first();
  await perRow.scrollIntoViewIfNeeded(); await perRow.screenshot({ path: (process.env.OUT || __dirname + '/shots') + '/1440/18-g6-amounts-on-screen.png' });
  await b.close();
})();

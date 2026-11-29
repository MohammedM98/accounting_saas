#!/usr/bin/env node
/* Builds the owner's overview of the whole system, in Arabic:
 *   docs/ar/structure.md    Markdown with mermaid diagrams
 *   docs/ar/structure.html  one self-contained page with inline SVG diagrams
 * Both come from the one text in scripts/structure-content.md, so they cannot drift apart.
 * Tables, their packages and the three ER diagrams are read from docs/database.md.
 *
 * Usage:
 *   npm i --no-save --prefix /tmp/sx @dagrejs/dagre@1.1.4      (layout of the diagrams)
 *   NODE_PATH=/tmp/sx/node_modules node scripts/build-structure.cjs [--artifact out.html] [--check]
 * --artifact also writes the page without <html>/<head>/<body>, for publishing as an Artifact.
 * --check    re-reads the two written files and compares their counts with the plan.
 */
const fs = require('fs');
const path = require('path');
const dagre = require('@dagrejs/dagre');

const ROOT = path.resolve(__dirname, '..');
const read = (p) => fs.readFileSync(path.join(ROOT, p), 'utf8');
const args = process.argv.slice(2);
const argAfter = (flag) => (args.includes(flag) ? args[args.indexOf(flag) + 1] : null);

// ───────────────────────── the plan files ─────────────────────────
const db = read('docs/database.md');
const plan = read('docs/accounting-saas.md');

const GROUPS = [
  { key: 'sys', re: /^## 3\. Tables: System/m, ar: 'النظام' },
  { key: 'acc', re: /^## 4\. Tables: Accounting/m, ar: 'المحاسبة' },
  { key: 'trd', re: /^## 5\. Tables: Trade/m, ar: 'التجارة' },
];
const groupStarts = GROUPS.map((g) => db.search(g.re)).concat(db.search(/^## 6\. ER diagrams/m));
const TABLES = {}; // name → { group, pk }
for (const m of db.matchAll(/^###\s+`([a-z_]+)`\s*\n+Package:\s*(PK-\d\d)/gm)) {
  const gi = groupStarts.findIndex((s, i) => m.index > s && m.index < groupStarts[i + 1]);
  TABLES[m[1]] = { group: GROUPS[gi].key, pk: m[2] };
}
const tablesOf = (key) => Object.keys(TABLES).filter((t) => TABLES[t].group === key);

// tables of each package in creation order, from section 2 of database.md
const PK_TABLES = {};
for (const m of db.matchAll(/^\|\s*\d+\s*\|\s*(PK-\d\d)[^|]*\|([^|]*)\|/gm)) {
  PK_TABLES[m[1]] = [...m[2].matchAll(/`([a-z_]+)`/g)].map((x) => x[1]);
}

// the three ER diagrams of database.md, as text and as edges
const erSource = (title) => {
  const m = db.match(new RegExp('### ' + title.replace('.', '\\.') + '[^\\n]*\\n+```mermaid\\n([\\s\\S]*?)```'));
  if (!m) throw new Error('ER diagram not found: ' + title);
  return m[1].trimEnd();
};
const CARD = { '||': 'one', '|o': 'zero-one', 'o|': 'zero-one', '}o': 'zero-many', 'o{': 'zero-many', '}|': 'one-many', '|{': 'one-many' };
const parseEr = (text) =>
  [...text.matchAll(/^\s*([a-z_]+)\s+(\|\||\|o|\}o|\}\|)(--|\.\.)(\|\||o\||o\{|\|\{)\s+([a-z_]+)\s*:\s*(\S+)/gm)].map((m) => {
    let e = { a: m[1], b: m[5], ca: CARD[m[2]], cb: CARD[m[4]], dashed: m[3] === '..', label: m[6], line: m[0].trim() };
    if (e.ca.endsWith('many')) e = { ...e, a: e.b, b: e.a, ca: e.cb, cb: e.ca }; // parent first
    return e;
  });
const ER = {
  sys: { text: erSource('6.1 System') },
  acc: { text: erSource('6.2 Accounting') },
  trd: { text: erSource('6.3 Trade') },
};
for (const k of Object.keys(ER)) ER[k].edges = parseEr(ER[k].text);

// the fourth diagram: every table, main relations only. Each pair must exist in the three above.
const MAIN = `tenants>users tenants>branches tenants>currencies tenants>roles tenants>tenant_settings
tenants>document_sequences tenants>audit_logs tenants>attachments tenants>subscriptions plans>subscriptions
roles>permissions roles>users users>sessions users>password_reset_tokens
currencies>exchange_rates fiscal_years>periods periods>journal_entries journal_entries>journal_lines
accounts>journal_lines cost_centers>journal_lines partners>journal_lines accounts>taxes
partners>invoices invoices>invoice_items taxes>invoice_items accounts>cash_accounts partners>vouchers
cash_accounts>vouchers vouchers>voucher_allocations invoices>voucher_allocations vouchers>cheques
cheques>cheque_events journal_entries>invoices journal_entries>vouchers journal_entries>cheque_events`
  .split(/\s+/)
  .map((pair) => {
    const [a, b] = pair.split('>');
    const all = [...ER.sys.edges, ...ER.acc.edges, ...ER.trd.edges];
    const e = all.find((x) => x.a === a && x.b === b);
    if (!e) throw new Error('main relation not in database.md: ' + pair);
    return e;
  });

// ───────────────────────── small helpers ─────────────────────────
const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
const isAr = (s) => /[؀-ۿ]/.test(s);
const textW = (s, size, mono) =>
  [...s].reduce((w, ch) => w + size * (/[؀-ۿ]/.test(ch) ? 0.58 : mono ? 0.62 : /\s/.test(ch) ? 0.3 : /[A-Z]/.test(ch) ? 0.7 : 0.58), 0);
// a label line that starts with ` is code: left to right, monospace
const lineOf = (raw) => (raw.startsWith('`') ? { t: raw.replace(/`/g, ''), mono: true } : { t: raw, mono: false });
const svgText = (x, y, raw, cls = '', anchor = 'middle') => {
  const l = typeof raw === 'string' ? lineOf(raw) : raw;
  const c = [cls, l.mono ? 'mono' : ''].filter(Boolean).join(' ');
  return `<text x="${r(x)}" y="${r(y)}" text-anchor="${anchor}" direction="${isAr(l.t) ? 'rtl' : 'ltr'}"${c ? ` class="${c}"` : ''}>${esc(l.t)}</text>`;
};
const r = (n) => Math.round(n * 10) / 10;
let uid = 0;

const markers = (id) => `<defs>
<marker id="${id}-arrow" markerUnits="userSpaceOnUse" markerWidth="10" markerHeight="10" refX="9" refY="5" orient="auto"><path d="M0,1 L9,5 L0,9 z" class="arrowhead"/></marker>
<marker id="${id}-one" markerUnits="userSpaceOnUse" markerWidth="16" markerHeight="14" refX="16" refY="7" orient="auto-start-reverse"><path d="M8,2 V12 M12,2 V12" class="end"/></marker>
<marker id="${id}-zero-one" markerUnits="userSpaceOnUse" markerWidth="16" markerHeight="14" refX="16" refY="7" orient="auto-start-reverse"><circle cx="5" cy="7" r="3.2" class="end ring"/><path d="M12,2 V12" class="end"/></marker>
<marker id="${id}-zero-many" markerUnits="userSpaceOnUse" markerWidth="16" markerHeight="14" refX="16" refY="7" orient="auto-start-reverse"><circle cx="4" cy="7" r="3.2" class="end ring"/><path d="M8,7 L16,1.5 M8,7 H16 M8,7 L16,12.5" class="end"/></marker>
<marker id="${id}-one-many" markerUnits="userSpaceOnUse" markerWidth="16" markerHeight="14" refX="16" refY="7" orient="auto-start-reverse"><path d="M5,2 V12 M8,7 L16,1.5 M8,7 H16 M8,7 L16,12.5" class="end"/></marker>
</defs>`;

const smooth = (pts) => {
  let d = `M${r(pts[0].x)},${r(pts[0].y)}`;
  if (pts.length < 3) return d + ` L${r(pts[1].x)},${r(pts[1].y)}`;
  for (let i = 0; i < pts.length - 1; i++) {
    const p0 = pts[i - 1] || pts[i], p1 = pts[i], p2 = pts[i + 1], p3 = pts[i + 2] || p2, k = 1 / 6;
    d += ` C${r(p1.x + (p2.x - p0.x) * k)},${r(p1.y + (p2.y - p0.y) * k)} ${r(p2.x - (p3.x - p1.x) * k)},${r(p2.y - (p3.y - p1.y) * k)} ${r(p2.x)},${r(p2.y)}`;
  }
  return d;
};

// ───────────────────────── graph diagrams (dagre) ─────────────────────────
/* spec: { label, dir, nodesep, ranksep, nodes:[{id,label,kind,group,foreign}], edges:[{a,b,label,dashed,ca,cb}],
 *         clusters:[{id,label,group,members}] }
 * kinds: table, box, gate, store, state, start */
function graphSvg(spec) {
  const id = 'g' + ++uid;
  const g = new dagre.graphlib.Graph({ multigraph: true, compound: !!spec.clusters });
  g.setGraph({ rankdir: spec.dir || 'RL', nodesep: spec.nodesep || 18, ranksep: spec.ranksep || 64, edgesep: 14, marginx: 12, marginy: 12 });
  for (const n of spec.nodes) {
    const lines = (n.label || '').split('\n').map(lineOf);
    const size = n.kind === 'table' ? 12.5 : 13;
    let width = Math.max(...lines.map((l) => textW(l.t, size, l.mono || n.kind === 'table'))) + 28;
    let height = n.kind === 'table' ? 30 : 16 + lines.length * 19;
    if (n.kind === 'start') width = height = 14;
    if (n.kind === 'state') width += 8;
    g.setNode(n.id, { ...n, lines, width: Math.ceil(width), height });
  }
  for (const c of spec.clusters || []) {
    g.setNode(c.id, { cluster: true, ...c });
    for (const m of c.members) g.setParent(m, c.id);
  }
  spec.edges.forEach((e, i) => {
    const lw = e.label ? textW(e.label.replace(/^`/, ''), 11.5, e.label.startsWith('`')) + 12 : 0;
    g.setEdge(e.a, e.b, { ...e, width: lw, height: e.label ? 18 : 0, labelpos: 'c' }, 'e' + i);
  });
  dagre.layout(g);
  const W = Math.ceil(g.graph().width), H = Math.ceil(g.graph().height);
  let out = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${W} ${H}" width="${W}" height="${H}" role="img" aria-label="${esc(spec.label)}">${markers(id)}`;
  for (const c of spec.clusters || []) {
    const n = g.node(c.id);
    out += `<rect x="${r(n.x - n.width / 2)}" y="${r(n.y - n.height / 2)}" width="${r(n.width)}" height="${r(n.height)}" rx="10" class="cluster ${c.group}"/>`;
    out += svgText(n.x + n.width / 2 - 10, n.y - n.height / 2 + 18, c.label, 'cluster-label ' + c.group, 'start');
  }
  let labels = '';
  for (const k of g.edges()) {
    const e = g.edge(k);
    const attrs = e.ca
      ? `marker-start="url(#${id}-${e.ca})" marker-end="url(#${id}-${e.cb})"`
      : `marker-end="url(#${id}-arrow)"`;
    out += `<path d="${smooth(e.points)}" class="edge${e.dashed ? ' dashed' : ''}" ${attrs}/>`;
    if (e.label) {
      labels += `<rect x="${r(e.x - e.width / 2)}" y="${r(e.y - 9)}" width="${r(e.width)}" height="18" rx="4" class="edge-label-bg"/>`;
      labels += svgText(e.x, e.y + 4, e.label, 'edge-label');
    }
  }
  out += labels;
  for (const v of g.nodes()) {
    const n = g.node(v);
    if (n.cluster) continue;
    const x = n.x - n.width / 2, y = n.y - n.height / 2;
    if (n.kind === 'start') { out += `<circle cx="${r(n.x)}" cy="${r(n.y)}" r="6" class="start"/>`; continue; }
    const cls = ['node', n.kind, n.group || '', n.foreign ? 'foreign' : ''].filter(Boolean).join(' ');
    const rx = n.kind === 'state' ? n.height / 2 : 7;
    out += `<g${n.kind === 'table' ? ` data-table="${n.id}"` : ''}><rect x="${r(x)}" y="${r(y)}" width="${n.width}" height="${n.height}" rx="${rx}" class="${cls}"/>`;
    n.lines.forEach((l, i) => {
      const ty = n.y - ((n.lines.length - 1) * 19) / 2 + i * 19 + 4.5;
      out += svgText(n.x, ty, n.kind === 'table' ? { t: l.t, mono: true } : l, 'node-text' + (i ? ' sub' : ''));
    });
    out += '</g>';
  }
  return out + '</svg>';
}

function erSpec(label, edges, home, opts = {}) {
  const names = [...new Set(edges.flatMap((e) => [e.a, e.b]))];
  for (const n of names) if (!TABLES[n]) throw new Error('unknown table in ER diagram: ' + n);
  // an entry is the product of its document, so the "posts" lines are laid out towards the journal
  const laid = edges.map((e) =>
    opts.flip !== false && (e.label === 'posts' || e.label === 'closed_by') ? { ...e, a: e.b, b: e.a, ca: e.cb, cb: e.ca } : e);
  return {
    label, dir: 'RL', nodesep: 14, ranksep: opts.labels === false ? 44 : 72,
    nodes: names.map((n) => ({ id: n, label: n, kind: 'table', group: TABLES[n].group, foreign: home && TABLES[n].group !== home })),
    edges: laid.map((e) => ({ ...e, label: opts.labels === false ? '' : '`' + e.label })),
    clusters: opts.clusters,
  };
}

// ───────────────────────── the diagrams ─────────────────────────
const D = {};

D['er-system'] = {
  caption: 'جداول النظام الـ 13. كل جدول يخص شركة يشير إلى `tenants`، وهذا الخط مرسوم هنا فقط',
  mermaid: ER.sys.text,
  svg: () => graphSvg(erSpec('مخطط علاقات جداول النظام', ER.sys.edges, 'sys')),
};
D['er-accounting'] = {
  caption: 'جداول المحاسبة الـ 9، ومعها `partners` من مجموعة التجارة لأن سطر القيد يسمّي الطرف',
  mermaid: ER.acc.text,
  svg: () => graphSvg(erSpec('مخطط علاقات جداول المحاسبة', ER.acc.edges, 'acc')),
};
D['er-trade'] = {
  caption: 'جداول التجارة الـ 8. كل مستند يشير إلى القيد الذي رحّله في `journal_entries`',
  mermaid: ER.trd.text,
  svg: () => graphSvg(erSpec('مخطط علاقات جداول التجارة', ER.trd.edges, 'trd')),
};
D['er-all'] = {
  caption: 'الجداول الثلاثون في مجموعاتها الثلاث، بالعلاقات الرئيسية فقط. خطوط `tenant_id` مرسومة لجداول النظام وحدها',
  mermaid: 'erDiagram\n' + MAIN.map((e) => '  ' + e.line).join('\n'),
  svg: () =>
    graphSvg(erSpec('الجداول الثلاثون معاً بالعلاقات الرئيسية', MAIN, null, {
      labels: false, flip: false,
      clusters: GROUPS.map((g) => ({ id: 'c-' + g.key, group: g.key, label: `${g.ar} (${tablesOf(g.key).length})`, members: tablesOf(g.key) })),
    })),
};

const flowMermaid = (spec, dir) =>
  `flowchart ${dir}\n` +
  spec.nodes.map((n) => `  ${n.id}["${n.label.replace(/`/g, '').replace(/\n/g, '<br/>')}"]`).join('\n') + '\n' +
  spec.edges.map((e) => `  ${e.a} ${e.dashed ? '-.' : '--'}${e.label ? ` "${e.label.replace(/`/g, '')}" ` : ''}${e.dashed ? '.->' : '-->'} ${e.b}`).join('\n');

const isolation = {
  label: 'ثلاث طبقات تعزل الشركات: الطلب، النموذج، قاعدة البيانات',
  nodes: [
    { id: 'req', kind: 'box', label: 'طلب من مستخدم داخل\n`/api/v1/…`' },
    { id: 'mw', kind: 'box', label: 'Middleware\nيضبط الشركة الحالية\n`TenantContext`' },
    { id: 'model', kind: 'box', label: 'النموذج\n`BelongsToTenant`\n`where tenant_id = current`' },
    { id: 'db', kind: 'store', label: 'MySQL\nمفتاح أجنبي مركّب\n`(tenant_id, x_id)`' },
    { id: 'nf', kind: 'box', label: 'سجل شركة أخرى\n`404`' },
  ],
  edges: [
    { a: 'req', b: 'mw', label: 'جلسة Sanctum' },
    { a: 'mw', b: 'model', label: 'الشركة من المستخدم' },
    { a: 'model', b: 'db', label: 'استعلام مصفّى' },
    { a: 'model', b: 'nf', label: 'لا يُرى', dashed: true },
  ],
};
D.isolation = {
  caption: 'الشركة تُحدَّد من المستخدم الداخل، لا من المدخلات. النموذج يصفّي كل استعلام، وقاعدة البيانات ترفض أي ربط بسجل شركة أخرى',
  mermaid: flowMermaid(isolation, 'TD'),
  svg: () => graphSvg({ ...isolation, dir: 'TB', ranksep: 44, nodesep: 48 }),
};

const gateway = {
  label: 'كل مصادر القيود تمرّ عبر PostingService وحدها إلى جدولي اليومية',
  nodes: [
    { id: 'manual', kind: 'box', label: 'قيد يومية يدوي' },
    { id: 'opening', kind: 'box', label: 'أرصدة افتتاحية' },
    { id: 'invoice', kind: 'box', label: 'اعتماد فاتورة أو مرتجع' },
    { id: 'voucher', kind: 'box', label: 'ترحيل سند قبض أو سند صرف' },
    { id: 'cheque', kind: 'box', label: 'حدث شيك' },
    { id: 'closing', kind: 'box', label: 'إغلاق سنة مالية' },
    { id: 'reversal', kind: 'box', label: 'عكس قيد' },
    { id: 'ps', kind: 'gate', label: '`PostingService`\nمتوازن؟ فترة مفتوحة؟\nحساب فرعي نشط؟' },
    { id: 'journal', kind: 'store', label: '`journal_entries`\n`journal_lines`' },
  ],
  edges: [
    ...['manual', 'opening', 'invoice', 'voucher', 'cheque', 'closing', 'reversal'].map((a) => ({ a, b: 'ps' })),
    { a: 'ps', b: 'journal', label: 'يكتب في معاملة واحدة' },
  ],
};
D.gateway = {
  caption: 'سبعة أنواع من المصادر وبوابة واحدة. لا شيء غير `PostingService` يكتب في `journal_entries` أو `journal_lines`',
  mermaid: flowMermaid(gateway, 'LR'),
  svg: () => graphSvg({ ...gateway, ranksep: 96, nodesep: 10 }),
};

// state diagrams: [id, Arabic label], edges [from, to, label]; '*' is the start
const stateDiagram = (label, caption, states, edges) => {
  const spec = {
    label, ranksep: 70, nodesep: 22,
    nodes: [{ id: '*', kind: 'start' }, ...states.map(([id, ar]) => ({ id, kind: 'state', label: `${ar}\n\`${id}` }))],
    edges: edges.map(([a, b, l]) => ({ a, b, label: l || '' })),
  };
  return {
    caption,
    mermaid:
      'stateDiagram-v2\n  direction LR\n' +
      states.map(([id, ar]) => `  state "${ar}" as ${id}`).join('\n') + '\n' +
      edges.map(([a, b, l]) => `  ${a === '*' ? '[*]' : a} --> ${b}${l ? ' : ' + l : ''}`).join('\n'),
    svg: () => graphSvg(spec),
  };
};
D['st-entry'] = stateDiagram('حالات قيد اليومية', 'قيد اليومية: المرحَّل لا يُعدَّل، يُعكس بقيد جديد',
  [['draft', 'مسودة'], ['posted', 'مرحَّل'], ['reversed', 'معكوس']],
  [['*', 'draft', 'قيد يدوي'], ['*', 'posted', 'قيد من مستند'], ['draft', 'posted', 'ترحيل'], ['posted', 'reversed', 'عكس بقيد جديد']]);
D['st-invoice'] = stateDiagram('حالات الفاتورة', 'الفاتورة: بعد الاعتماد لا يغيّر حالتها إلا خدمات السندات والمرتجعات والشيكات',
  [['draft', 'مسودة'], ['approved', 'معتمدة'], ['partially_paid', 'مسدَّدة جزئياً'], ['paid', 'مسدَّدة'], ['cancelled', 'ملغاة بمرتجع']],
  [['*', 'draft'], ['draft', 'approved', 'اعتماد'], ['approved', 'partially_paid', 'سند يسدّد جزءاً'], ['partially_paid', 'paid', 'اكتمال السداد'], ['approved', 'cancelled', 'مرتجع كامل']]);
D['st-voucher'] = stateDiagram('حالات السند', 'السند: المرحَّل لا يُلغى إلا بسند عاكس',
  [['draft', 'مسودة'], ['posted', 'مرحَّل'], ['reversed', 'معكوس']],
  [['*', 'draft'], ['draft', 'posted', 'ترحيل'], ['posted', 'reversed', 'سند عاكس']]);
D['st-cheque'] = stateDiagram('حالات الشيك الوارد', 'الشيك الوارد: كل انتقال سطر في `cheque_events` مع قيده',
  [['in_hand', 'في الصندوق'], ['deposited', 'مودَع'], ['collected', 'محصَّل'], ['bounced', 'مرتجع']],
  [['*', 'in_hand', 'استلام بسند قبض'], ['in_hand', 'deposited', 'إيداع'], ['deposited', 'collected', 'تحصيل'], ['deposited', 'bounced', 'ارتجاع']]);
D['st-period'] = stateDiagram('حالات الفترة', 'الفترة: المقفلة لا تقبل شيئاً',
  [['open', 'مفتوحة'], ['locked', 'مقفلة']],
  [['*', 'open'], ['open', 'locked', 'إقفال'], ['locked', 'open', 'فتح آخر فترة مقفلة']]);
D['st-year'] = stateDiagram('حالات السنة المالية', 'السنة المالية: تُغلق حين تُقفل كل فتراتها ويتوازن ميزان المراجعة',
  [['open', 'مفتوحة'], ['closed', 'مغلقة']],
  [['*', 'open'], ['open', 'closed', 'إغلاق السنة']]);
D['st-subscription'] = stateDiagram('حالات الاشتراك', 'الاشتراك: المنتهي والموقوف يجعلان الشركة للقراءة فقط',
  [['trial', 'تجريبي'], ['active', 'نشط'], ['expired', 'منتهٍ'], ['suspended', 'موقوف']],
  [['*', 'trial', 'تسجيل الشركة'], ['trial', 'active'], ['active', 'expired'], ['expired', 'suspended']]);

// ── the layers, drawn by hand ──
const LAYERS_MERMAID = `flowchart TD
  browser["المتصفح<br/>واجهة عربية من اليمين إلى اليسار"]
  subgraph spa["تطبيق React + TypeScript + Vite"]
    screens["features: مجلد لكل شاشة"]
    shared["components/shared: المكوّنات المشتركة الـ 14"]
    lib["lib: عميل الـ API، تنسيق المبالغ والتواريخ، الصلاحيات"]
  end
  subgraph api["Laravel API"]
    mw["Middleware<br/>Sanctum + TenantContext"]
    ctl["Controller<br/>صلاحية، خدمة واحدة، Resource"]
    svc["Service<br/>معاملة واحدة"]
    ps["PostingService<br/>البوابة الوحيدة إلى اليومية"]
    mw --> ctl --> svc --> ps
  end
  mysql[("MySQL 8<br/>30 جدولاً، decimal(18,4)")]
  redis[("Redis<br/>الذاكرة المؤقتة والطوابير")]
  jobs["مهام الطوابير<br/>تحمل رقم الشركة"]
  browser --> spa
  spa -- "/api/v1 · JSON · جلسة Sanctum" --> mw
  svc --> mysql
  ps -- "journal_entries + journal_lines" --> mysql
  svc -- "مهمة" --> redis
  redis --> jobs
  jobs --> mysql`;

function layersSvg() {
  const id = 'g' + ++uid;
  const W = 920, X0 = 16, X1 = W - 16;
  let o = '';
  const band = (y, h, title) => {
    o += `<rect x="${X0}" y="${y}" width="${X1 - X0}" height="${h}" rx="10" class="band"/>`;
    o += svgText(X1 - 16, y + 26, title, 'band-title', 'start');
  };
  const box = (x, y, w, h, lines, cls = 'box') => {
    o += `<rect x="${x}" y="${y}" width="${w}" height="${h}" rx="7" class="node ${cls}"/>`;
    const ls = lines.map(lineOf);
    ls.forEach((l, i) => { o += svgText(x + w / 2, y + h / 2 - ((ls.length - 1) * 19) / 2 + i * 19 + 4.5, l, 'node-text' + (i ? ' sub' : '')); });
  };
  const arrow = (x1, y1, x2, y2, dashed) => { o += `<path d="M${x1},${y1} L${x2},${y2}" class="edge${dashed ? ' dashed' : ''}" marker-end="url(#${id}-arrow)"/>`; };
  const note = (x, y, raw) => {
    const l = lineOf(raw), w = textW(l.t, 11.5, l.mono) + 14;
    o += `<rect x="${r(x - w / 2)}" y="${y - 9}" width="${r(w)}" height="18" rx="4" class="edge-label-bg"/>` + svgText(x, y + 4, l, 'edge-label');
  };

  // 1 browser
  band(16, 44, 'المتصفح: واجهة عربية من اليمين إلى اليسار، على الحاسوب والهاتف');
  arrow(460, 60, 460, 82);
  // 2 React app
  band(84, 104, 'تطبيق React + TypeScript + Vite');
  box(612, 124, 276, 52, ['`features/<area>/<screen>/', 'مجلد لكل شاشة، بلا أي حساب']);
  box(322, 124, 276, 52, ['`components/shared/', 'المكوّنات المشتركة الـ 14']);
  box(32, 124, 276, 52, ['`lib/', 'عميل الـ API، المبالغ والتواريخ، الصلاحيات']);
  arrow(460, 188, 460, 238);
  note(460, 213, '`/api/v1 · JSON · Sanctum cookie');
  // 3 Laravel API
  band(240, 188, 'Laravel API: خمس وحدات في backend/app/Modules');
  const px = [698, 480, 262, 44], pw = 178;
  box(px[0], 332, pw, 72, ['Middleware', 'جلسة Sanctum', '`TenantContext']);
  box(px[1], 332, pw, 72, ['Controller', 'صلاحية، خدمة واحدة،', 'ثم Resource']);
  box(px[2], 332, pw, 72, ['Service', 'كل كتابة في', 'معاملة واحدة']);
  box(px[3], 332, pw, 72, ['`PostingService', 'البوابة الوحيدة', 'إلى اليومية'], 'gate');
  for (let i = 0; i < 3; i++) arrow(px[i], 368, px[i + 1] + pw + 2, 368);
  ['Core', 'Accounting', 'Trade', 'Reports', 'Platform'].forEach((m, i) => {
    const w = 160, x = X1 - 16 - (i + 1) * w - i * 12;
    o += `<rect x="${x}" y="282" width="${w}" height="32" rx="16" class="node chip"/>` + svgText(x + w / 2, 302.5, '`' + m, 'node-text');
  });
  // 4 data
  band(476, 108, 'البيانات والعمل في الخلفية');
  box(44, 516, 396, 52, ['MySQL 8', '30 جدولاً، المبالغ decimal(18,4)، وكل جدول شركة فيه tenant_id'], 'store');
  box(480, 516, 180, 52, ['Redis', 'الذاكرة المؤقتة والطوابير'], 'store');
  box(700, 516, 176, 52, ['مهام الطوابير', 'تحمل رقم الشركة']);
  arrow(133, 404, 133, 514);
  note(133, 452, '`journal_entries + journal_lines');
  arrow(351, 404, 351, 514);
  note(351, 452, 'قراءة وكتابة');
  o += `<path d="M420,404 C420,470 570,450 570,514" class="edge dashed" marker-end="url(#${id}-arrow)"/>`;
  note(540, 452, 'مهمة إلى الطابور');
  arrow(662, 542, 698, 542, true);
  o += `<path d="M788,570 C788,600 242,600 242,570" class="edge dashed" marker-end="url(#${id}-arrow)"/>`;
  return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${W} 612" width="${W}" height="612" role="img" aria-label="طبقات النظام: المتصفح، تطبيق React، واجهة Laravel، ثم MySQL و Redis والطوابير">${markers(id)}${o}</svg>`;
}
D.layers = {
  caption: 'الطلب ينزل من الشاشة إلى قاعدة البيانات عبر طبقة واحدة في كل مرة. الخط المتقطع عمل في الخلفية',
  mermaid: LAYERS_MERMAID,
  svg: layersSvg,
};

// ── the sequence: approving a sales invoice ──
const SEQ = {
  actors: [['ui', 'الشاشة', 'React'], ['mw', 'Middleware', ''], ['ctl', 'Controller', ''], ['svc', 'خدمة الفواتير', 'Trade'], ['ps', 'PostingService', 'Accounting'], ['db', 'MySQL', '']],
  steps: [
    { a: 'ui', b: 'mw', t: 'زر «اعتماد»', code: 'POST /api/v1/invoices/{id}/approve' },
    { at: 'mw', t: 'جلسة Sanctum، ثم الشركة من المستخدم', code: 'TenantContext' },
    { a: 'mw', b: 'ctl', t: 'الطلب داخل سياق الشركة' },
    { at: 'ctl', t: 'الصلاحية، وإلا 403', code: 'invoices.approve' },
    { a: 'ctl', b: 'svc', t: 'دالة خدمة واحدة' },
    { frame: 'start' },
    { a: 'svc', b: 'db', t: 'المجاميع من السطور، وتثبيت نسبة الضريبة', code: 'invoices · invoice_items' },
    { a: 'svc', b: 'db', t: 'رقم الفاتورة من سلسلة SI', code: 'document_sequences · SELECT … FOR UPDATE' },
    { a: 'svc', b: 'ps', t: 'قيد الفاتورة', code: 'type = sales_invoice' },
    { at: 'ps', t: 'متوازن، فترة مفتوحة، حسابات فرعية نشطة' },
    { a: 'ps', b: 'db', t: 'رقم القيد من سلسلة JV، ثم القيد مرحَّلاً', code: 'journal_entries · journal_lines' },
    { a: 'ps', b: 'svc', t: 'القيد', ret: true },
    { a: 'svc', b: 'db', t: 'الفاتورة تصير معتمدة وتحمل رقم قيدها', code: 'status = approved · journal_entry_id' },
    { frame: 'end' },
    { a: 'svc', b: 'ctl', t: 'الفاتورة المعتمدة', ret: true },
    { a: 'ctl', b: 'ui', t: 'الرد عبر Resource', code: '200 { "data": { … } }', ret: true },
  ],
};
function sequenceSvg() {
  const id = 'g' + ++uid;
  const COL = 168, GUT = 36, n = SEQ.actors.length, W = n * COL + GUT + 16;
  const xs = Object.fromEntries(SEQ.actors.map(([k], i) => [k, W - GUT - COL * (i + 0.5)]));
  let o = '', y = 84, no = 0, frameY = 0, frames = '';
  for (const s of SEQ.steps) {
    if (s.frame === 'start') { frameY = y - 14; y += 22; continue; }
    if (s.frame === 'end') {
      const xl = xs.db - COL / 2 + 8, xr = xs.svc + COL / 2 - 8;
      frames += `<rect x="${xl}" y="${frameY}" width="${xr - xl}" height="${y - frameY - 12}" rx="8" class="frame"/>` +
        svgText(xr - 10, frameY + 17, 'معاملة واحدة في قاعدة البيانات', 'frame-label', 'start');
      y += 14; continue;
    }
    no++;
    const h = s.code ? 62 : 46;
    o += `<circle cx="${W - 18}" cy="${y + h - 22}" r="10" class="step-dot"/>` + svgText(W - 18, y + h - 18, String(no), 'step-no mono');
    if (s.at) {
      const w = Math.max(textW(s.t, 12.5), s.code ? textW(s.code, 11.5, true) : 0) + 24;
      o += `<rect x="${r(xs[s.at] - w / 2)}" y="${y}" width="${r(w)}" height="${h - 10}" rx="7" class="node box"/>`;
      o += svgText(xs[s.at], y + 21, s.t, 'seq-text');
      if (s.code) o += svgText(xs[s.at], y + 39, '`' + s.code, 'seq-code');
    } else {
      const x1 = xs[s.a], x2 = xs[s.b], mid = (x1 + x2) / 2, ay = y + h - 22;
      o += svgText(mid, y + (s.code ? 14 : 16), s.t, 'seq-text');
      if (s.code) o += svgText(mid, y + 32, '`' + s.code, 'seq-code');
      o += `<path d="M${x1},${ay} L${x2},${ay}" class="edge${s.ret ? ' dashed' : ''}" marker-end="url(#${id}-arrow)"/>`;
    }
    y += h;
  }
  const H = y + 8;
  let head = '';
  for (const [k, title, sub] of SEQ.actors) {
    head += `<path d="M${xs[k]},56 V${H - 8}" class="lifeline"/>`;
    head += `<rect x="${xs[k] - 70}" y="12" width="140" height="44" rx="7" class="node ${k === 'ps' ? 'gate' : 'box'}"/>`;
    head += svgText(xs[k], sub ? 31 : 39, isAr(title) ? title : '`' + title, 'node-text');
    if (sub) head += svgText(xs[k], 48, '`' + sub, 'node-text sub');
  }
  return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${W} ${H}" width="${W}" height="${H}" role="img" aria-label="تسلسل اعتماد فاتورة مبيعات من الشاشة إلى قيد مرحَّل">${markers(id)}${frames}${head}${o}</svg>`;
}
const seqNames = { ui: 'الشاشة', mw: 'Middleware', ctl: 'Controller', svc: 'خدمة الفواتير', ps: 'PostingService', db: 'MySQL' };
D.sequence = {
  caption: 'اعتماد فاتورة مبيعات. الخطوات 6 إلى 12 معاملة واحدة: إن فشلت واحدة تراجعت كلها، ومعها الرقمان المأخوذان',
  mermaid:
    'sequenceDiagram\n  autonumber\n' +
    SEQ.actors.map(([k]) => `  participant ${k} as ${seqNames[k]}`).join('\n') + '\n' +
    SEQ.steps.map((s) => {
      if (s.frame === 'start') return '  rect rgba(128, 128, 128, 0.12)\n  Note over svc,db: معاملة واحدة في قاعدة البيانات';
      if (s.frame === 'end') return '  end';
      const text = (s.t + (s.code ? ' — ' + s.code : '')).replace(/;/g, '،');
      return s.at ? `  ${s.at}->>${s.at}: ${text}` : `  ${s.a}${s.ret ? '-->>' : '->>'}${s.b}: ${text}`;
    }).join('\n'),
  svg: sequenceSvg,
};

// ── the calendar of the 13 packages (HTML only; the Markdown file has the table) ──
const PACKAGES = [
  ['PK-00', 'الأساس والأتمتة', 0, 1], ['PK-01', 'الشركات والدخول', 1, 2], ['PK-02', 'المستخدمون والأدوار وأمان الحساب', 2, 2.5],
  ['PK-03', 'الإعدادات والترقيم وسجل التدقيق', 2.5, 3], ['PK-04', 'شجرة الحسابات والعملات والفترات', 3, 4.5],
  ['PK-05', 'اليومية ومحرك الترحيل', 4.5, 7], ['PK-06', 'الأطراف والضرائب والصناديق', 7, 8], ['PK-07', 'الفواتير والمرتجعات', 8, 10],
  ['PK-08', 'السندات والشيكات', 10, 12], ['PK-09', 'التقارير ولوحة المعلومات', 12, 14], ['PK-10', 'الاشتراكات ومالك المنصة', 14, 14.5],
  ['PK-11', 'استيراد البيانات وتصديرها', 14.5, 15], ['PK-12', 'الإطلاق', 15, 16],
];
const MILESTONES = [['M1', 3, 'الأساس'], ['M2', 7, 'الدفاتر'], ['M3', 12, 'العمل اليومي'], ['M4', 14, 'القوائم'], ['M5', 16, 'الإطلاق']];
function timelineSvg() {
  const W = 920, LBL = 300, XR = W - LBL, XL = 20, WK = (XR - XL) / 16, ROW = 28, TOP = 40;
  const x = (t) => XR - t * WK;
  const H = TOP + PACKAGES.length * ROW + 48;
  let o = '';
  for (let w = 1; w <= 16; w++) {
    o += `<path d="M${r(x(w))},${TOP - 6} V${TOP + PACKAGES.length * ROW}" class="grid"/>`;
    o += svgText(x(w - 0.5), 24, String(w), 'axis mono');
  }
  o += `<path d="M${r(x(0))},${TOP - 6} V${TOP + PACKAGES.length * ROW}" class="grid"/>`;
  o += svgText(W - 12, 24, 'الأسبوع', 'axis', 'start');
  PACKAGES.forEach(([code, name, t0, t1], i) => {
    const y = TOP + i * ROW;
    o += svgText(W - 12, y + 18, '`' + code, 'row-code', 'end');
    o += svgText(W - 70, y + 18, name, 'row-name', 'start');
    o += `<rect x="${r(x(t1) + 1.5)}" y="${y + 6}" width="${r((t1 - t0) * WK - 3)}" height="16" rx="4" class="bar${code === 'PK-05' ? ' key' : ''}"/>`;
  });
  const by = TOP + PACKAGES.length * ROW;
  for (const [m, w, name] of MILESTONES) {
    o += `<path d="M${r(x(w))},${TOP - 6} V${by + 10}" class="milestone"/>`;
    o += svgText(x(w) + 4, by + 24, '`' + m, 'axis', 'start') + svgText(x(w) + 4, by + 40, name, 'axis', 'end');
  }
  return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${W} ${H}" width="${W}" height="${H}" role="img" aria-label="تقويم الحزم الثلاث عشرة على ستة عشر أسبوعاً مع خمسة معالم">${o}</svg>`;
}
D.timeline = {
  htmlOnly: true,
  caption: 'الحزم الـ 13 على 16 أسبوعاً، الزمن يجري من اليمين إلى اليسار. المميَّزة هي `PK-05`، محرك الترحيل، أطول حزمة. الخطوط الرأسية هي المعالم الخمسة',
  svg: timelineSvg,
};

// the key to the line ends of the ER diagrams (HTML only)
function legendSvg() {
  const id = 'g' + ++uid;
  const items = [['one', 'واحد بالضبط'], ['zero-one', 'صفر أو واحد'], ['zero-many', 'صفر أو أكثر'], ['one-many', 'واحد أو أكثر']];
  let o = '';
  items.forEach(([k, ar], i) => {
    const xr = 620 - i * 152;
    o += `<path d="M${xr},16 H${xr - 44}" class="edge" marker-end="url(#${id}-${k})"/>` + svgText(xr - 52, 20.5, ar, 'axis', 'start');
  });
  return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 640 32" width="640" height="32" role="img" aria-label="مفتاح أطراف الخطوط: واحد بالضبط، صفر أو واحد، صفر أو أكثر، واحد أو أكثر">${markers(id)}${o}</svg>`;
}
D['er-legend'] = { htmlOnly: true, plain: true, svg: legendSvg };

// ───────────────────────── generated pieces of the text ─────────────────────────
const AR_ROW = require('./structure-rows.json'); // one Arabic line per table: what a row is
for (const t of Object.keys(TABLES)) if (!AR_ROW[t]) throw new Error('no Arabic line for table ' + t);
for (const t of Object.keys(AR_ROW)) if (!TABLES[t]) throw new Error('Arabic line for unknown table ' + t);

const GEN = {
  'rows-sys': () => rowsTable('sys'),
  'rows-acc': () => rowsTable('acc'),
  'rows-trd': () => rowsTable('trd'),
};
function rowsTable(key) {
  return ['| الجدول | الصف الواحد هو | الحزمة |', '| --- | --- | --- |']
    .concat(tablesOf(key).map((t) => `| \`${t}\` | ${AR_ROW[t]} | \`${TABLES[t].pk}\` |`))
    .join('\n');
}
const pkTables = (pk) => (PK_TABLES[pk] && PK_TABLES[pk].length ? PK_TABLES[pk].map((t) => '`' + t + '`').join('، ') : 'لا جداول');

let SRC = fs.readFileSync(path.join(__dirname, 'structure-content.md'), 'utf8')
  .replace(/\{\{gen:([a-z-]+)\}\}/g, (_, k) => GEN[k]())
  .replace(/\{\{pk-tables:(PK-\d\d)\}\}/g, (_, pk) => pkTables(pk));

// ───────────────────────── Markdown output ─────────────────────────
const md = SRC
  .replace(/^\{\{d:([a-z-]+)\}\}\n\n?/gm, (_, k) => {
    const d = D[k];
    if (!d) throw new Error('unknown diagram ' + k);
    if (d.htmlOnly) return '';
    return '```mermaid\n' + d.mermaid + '\n```\n\n' + d.caption + '.\n\n';
  })
  .replace(/^:::[a-z-]*\n/gm, '')
  .replace(/ \{#[a-z-]+\}$/gm, '')
  .replace(/\n{3,}/g, '\n\n');
fs.writeFileSync(path.join(ROOT, 'docs/ar/structure.md'), md);

// ───────────────────────── HTML output ─────────────────────────
const inline = (s) =>
  esc(s)
    .replace(/`([^`]+)`/g, '<code>$1</code>')
    .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
    .replace(/\[([^\]]+)\]\(([^)]+)\)/g, (_, t, u) => `<a href="${u.replace(/\.md$/, '.md')}">${t}</a>`);

function toHtml(src) {
  const blocks = src.replace(/^# .*\n/, '').split(/\n{2,}/);
  const toc = [];
  let html = '', open = false, grid = false, auto = 0;
  for (let b of blocks) {
    b = b.replace(/\s+$/, '');
    if (!b) continue;
    let m;
    if ((m = b.match(/^\{\{d:([a-z-]+)\}\}$/))) {
      const d = D[m[1]];
      html += d.plain
        ? `<div class="legend"><div class="scroll">${d.svg()}</div></div>`
        : `<figure class="fig${grid ? ' small' : ''}"><div class="scroll">${d.svg()}</div><figcaption>${inline(d.caption)}</figcaption></figure>`;
    } else if (b === ':::grid') { html += '<div class="fig-grid">'; grid = true; }
    else if (b === ':::') { html += '</div>'; grid = false; }
    else if ((m = b.match(/^(#{2,3}) (.*?)(?: \{#([a-z-]+)\})?$/))) {
      const id = m[3] || 's' + ++auto;
      if (m[1] === '##') {
        if (open) html += '</section>';
        html += `<section id="${id}"><h2>${inline(m[2])}</h2>`;
        open = true;
        toc.push({ id, text: m[2], sub: [] });
      } else {
        html += `<h3 id="${id}">${inline(m[2])}</h3>`;
        toc[toc.length - 1].sub.push({ id, text: m[2] });
      }
    } else if (b.startsWith('```')) {
      html += `<pre dir="ltr"><code>${esc(b.replace(/^```.*\n/, '').replace(/\n```$/, ''))}</code></pre>`;
    } else if (b.startsWith('|')) {
      const rows = b.split('\n').map((l) => l.replace(/^\|/, '').replace(/\|\s*$/, '').split('|').map((c) => c.trim()));
      const cell = (c, tag) => {
        const num = /^\**[\d.–]+\**$/.test(c);
        return `<${tag}${num ? ' class="num"' : ''}>${num ? `<bdi dir="ltr">${inline(c)}</bdi>` : inline(c)}</${tag}>`;
      };
      html += '<div class="tbl"><table><thead><tr>' + rows[0].map((c) => cell(c, 'th')).join('') + '</tr></thead><tbody>';
      for (const row of rows.slice(2)) html += `<tr${row[0].startsWith('**المجموع') ? ' class="total"' : ''}>` + row.map((c) => cell(c, 'td')).join('') + '</tr>';
      html += '</tbody></table></div>';
    } else if (/^(- |\d+\. )/.test(b)) {
      const ordered = /^\d/.test(b);
      const items = b.split(/\n(?=- |\d+\. )/).map((i) => i.replace(/^(- |\d+\. )/, '').replace(/\n\s+/g, ' '));
      html += `<${ordered ? 'ol' : 'ul'}>` + items.map((i) => `<li>${inline(i)}</li>`).join('') + `</${ordered ? 'ol' : 'ul'}>`;
    } else if (b.startsWith(':::stats')) {
      const items = b.split('\n').slice(1).filter((l) => l !== ':::').map((l) => l.split('|').map((c) => c.trim()));
      html += '<dl class="stats">' + items.map(([n, label]) => `<div><dt>${inline(label)}</dt><dd><bdi dir="ltr">${n}</bdi></dd></div>`).join('') + '</dl>';
    } else {
      html += `<p>${inline(b.replace(/\n/g, ' '))}</p>`;
    }
  }
  if (open) html += '</section>';
  return { html, toc };
}

// the stats strip is a table in Markdown and a ledger line in HTML
const htmlSrc = SRC.replace(/\| البند \| العدد \|\n\| --- \| --- \|\n((?:\|.*\n)+)/, (_, rows) =>
  ':::stats\n' + rows.trim().split('\n').map((l) => { const c = l.split('|').map((x) => x.trim()); return `${c[2]}|${c[1]}`; }).join('\n') + '\n:::\n');
const TITLE = SRC.match(/^# (.*)$/m)[1];
const { html: body, toc } = toHtml(htmlSrc.replace(/^# .*\n+/, ''));
const lead = body.match(/^<p>.*?<\/p>/)[0];
const rest = body.slice(lead.length);

const CSS = fs.readFileSync(path.join(__dirname, 'structure-page.css'), 'utf8');
const JS = `
(function(){
  var root=document.documentElement, page=document.querySelector('.page');
  if(!root.getAttribute('dir')){root.setAttribute('dir','rtl');root.setAttribute('lang','ar');}
  var toc=document.getElementById('toc'), wide=window.matchMedia('(min-width: 961px)');
  function fit(){toc.open=wide.matches;} fit(); wide.addEventListener('change',fit);
  toc.addEventListener('click',function(e){if(e.target.closest('a')&&!wide.matches)toc.open=false;});
  var btn=document.getElementById('theme');
  function dark(){var t=root.getAttribute('data-theme');return t?t==='dark':window.matchMedia('(prefers-color-scheme: dark)').matches;}
  function label(){btn.textContent=dark()?'الوضع الفاتح':'الوضع الداكن';}
  try{var s=localStorage.getItem('structure-theme');if(s)root.setAttribute('data-theme',s);}catch(e){}
  label();
  btn.addEventListener('click',function(){var t=dark()?'light':'dark';root.setAttribute('data-theme',t);try{localStorage.setItem('structure-theme',t);}catch(e){}label();});
  var links=[].slice.call(toc.querySelectorAll('a')), map={};
  links.forEach(function(a){map[a.getAttribute('href').slice(1)]=a;});
  if('IntersectionObserver' in window){
    var io=new IntersectionObserver(function(es){es.forEach(function(e){if(e.isIntersecting){links.forEach(function(a){a.removeAttribute('aria-current');});var a=map[e.target.id];if(a)a.setAttribute('aria-current','true');}});},{rootMargin:'-10% 0px -80% 0px'});
    page.querySelectorAll('section[id], h3[id]').forEach(function(el){io.observe(el);});
  }
})();`;

const nav = toc.map((s) =>
  `<li><a href="#${s.id}">${inline(s.text)}</a>${s.sub.length ? '<ul>' + s.sub.map((x) => `<li><a href="#${x.id}">${inline(x.text)}</a></li>`).join('') + '</ul>' : ''}</li>`).join('');

const pageBody = (links) => `<div class="page" lang="ar" dir="rtl">
<div class="shell">
<aside class="side">
<p class="brand">${TITLE}</p>
<details id="toc" open><summary>الفهرس</summary><nav aria-label="فهرس الأقسام"><ol>${nav}</ol></nav></details>
<button type="button" id="theme" class="theme">الوضع الداكن</button>
</aside>
<main>
<header class="top">
<h1>${TITLE}</h1>
<div class="lead">${links ? lead : lead.replace(/<a href="[^"]*">([^<]*)<\/a>/g, '$1')}</div>
</header>
${rest}
</main>
</div>
</div>
<script>${JS}</script>`;

const FONTS = '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500&amp;family=IBM+Plex+Sans+Arabic:wght@400;500;600&amp;display=swap">';
fs.writeFileSync(path.join(ROOT, 'docs/ar/structure.html'),
  `<!doctype html>
<!-- Generated by scripts/build-structure.cjs from scripts/structure-content.md. Edit those, not this file. -->
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>${TITLE}</title>
${FONTS}
<style>${CSS}</style>
</head>
<body>
${pageBody(true)}
</body>
</html>
`);
if (argAfter('--artifact')) {
  fs.writeFileSync(argAfter('--artifact'),
    `<title>${TITLE}</title>\n<meta name="claude:viewport-fit-sides" content="cover">\n${FONTS}\n<style>${CSS}</style>\n${pageBody(false)}\n`);
}
console.log('built docs/ar/structure.md and docs/ar/structure.html');

// ───────────────────────── --check: the written files against the plan ─────────────────────────
if (args.includes('--check')) {
  const errors = [];
  const expect = (ok, msg) => { if (!ok) errors.push(msg); };
  const cells = (s) => s.replace(/<[^>]+>/g, '').replace(/&amp;/g, '&').replace(/[`*]/g, '').trim();
  // every table of a file as { heading, rows }, for Markdown and for HTML
  const mdTables = (text) => {
    const out = []; let heading = '';
    const lines = text.split('\n');
    for (let i = 0; i < lines.length; i++) {
      if (/^#{1,4} /.test(lines[i])) heading = lines[i].replace(/^#+ /, '');
      if (lines[i].startsWith('|') && !(lines[i - 1] || '').startsWith('|')) {
        const rows = [];
        for (let j = i; j < lines.length && lines[j].startsWith('|'); j++) rows.push(lines[j].replace(/^\|/, '').replace(/\|\s*$/, '').split('|').map(cells));
        out.push({ heading: cells(heading), rows: [rows[0], ...rows.slice(2)] });
      }
    }
    return out;
  };
  const htmlTables = (text) => {
    const out = [];
    for (const m of text.matchAll(/<h([23])[^>]*>(.*?)<\/h\1>|<table>([\s\S]*?)<\/table>/g)) {
      if (m[2] !== undefined) { out.heading = cells(m[2]); continue; }
      const rows = [...m[3].matchAll(/<tr[^>]*>([\s\S]*?)<\/tr>/g)].map((t) => [...t[1].matchAll(/<t[hd][^>]*>([\s\S]*?)<\/t[hd]>/g)].map((c) => cells(c[1])));
      out.push({ heading: out.heading, rows });
    }
    return out;
  };
  const planPk = Object.fromEntries([...plan.matchAll(/^\| (PK-\d\d) \| [^|]+\| ([\d.]+) \| (\d+) \| (\d+) \|/gm)].map((m) => [m[1], [m[2], m[3], m[4]]]));
  const planScreens = Object.fromEntries([...plan.matchAll(/^\| (S\d) [^|]+\|[^|]+\| (\d+) \|/gm)].map((m) => [m[1], m[2]]));
  const planModules = plan.match(/\*\*Code modules:\*\*(.*)/)[1].match(/\b[A-Z][a-z]+(?= \(|,|\.)/g).filter((x, i, a) => a.indexOf(x) === i);
  const names = Object.keys(TABLES);
  expect(names.length === 30, `database.md has ${names.length} tables, not 30`);
  expect(Object.keys(planPk).length === 13 && Object.keys(planScreens).length === 5 && planModules.length === 5, 'could not read A3, A5 or A7 of the plan');

  const checkFile = (file, tables, text) => {
    const find = (h) => tables.filter((t) => t.heading.includes(h));
    // 30 tables, one line each, with the package of database.md
    const rows = ['النظام', 'المحاسبة', 'التجارة'].flatMap((g) => find('سطر لكل جدول: ' + g).flatMap((t) => t.rows.slice(1)));
    expect(rows.length === 30, `${file}: ${rows.length} table lines, expected 30`);
    expect(rows.map((x) => x[0]).sort().join() === [...names].sort().join(), `${file}: the table lines are not the 30 tables of database.md`);
    for (const x of rows) expect(TABLES[x[0]] && TABLES[x[0]].pk === x[2], `${file}: ${x[0]} is listed under ${x[2]}`);
    // 56 screens in 5 groups
    const sc = find('الشاشات الـ 56')[0].rows.slice(1).filter((x) => /^S\d/.test(x[0]));
    expect(sc.length === 5, `${file}: ${sc.length} screen groups, expected 5`);
    expect(sc.reduce((s, x) => s + Number(x[2]), 0) === 56, `${file}: screens do not add up to 56`);
    for (const x of sc) expect(planScreens[x[0].slice(0, 2)] === x[2], `${file}: ${x[0]} has ${x[2]} screens, the plan says ${planScreens[x[0].slice(0, 2)]}`);
    // 13 packages with the weeks, tables and screens of A7
    const pk = find('الحزم الـ 13')[0].rows.slice(1).filter((x) => /^PK-/.test(x[0]));
    expect(pk.length === 13, `${file}: ${pk.length} packages, expected 13`);
    for (const x of pk) {
      expect(planPk[x[0]] && planPk[x[0]].join() === [x[2], x[3], x[4]].join(), `${file}: ${x[0]} is ${[x[2], x[3], x[4]]}, the plan says ${planPk[x[0]]}`);
      const listed = (x[6].match(/[a-z_]{4,}/g) || []);
      expect(listed.length === Number(x[3]) && listed.every((t) => TABLES[t] && TABLES[t].pk === x[0]), `${file}: tables listed for ${x[0]} do not match database.md`);
    }
    const sum = (i) => pk.reduce((s, x) => s + Number(x[i]), 0);
    expect(sum(2) === 16 && sum(3) === 30 && sum(4) === 56, `${file}: package totals are ${sum(2)}, ${sum(3)}, ${sum(4)}; expected 16, 30, 56`);
    // 5 modules
    const mods = find('وحدات الكود')[0].rows.slice(1).map((x) => x[0]);
    expect(mods.join() === planModules.join(), `${file}: modules are ${mods}, the plan says ${planModules}`);
    // every snake_case name that is used as a table exists in database.md
    const used = file.endsWith('.md')
      ? [...text.matchAll(/```mermaid\nerDiagram\n([\s\S]*?)```/g)].flatMap((m) => parseEr(m[1]).flatMap((e) => [e.a, e.b]))
      : [...text.matchAll(/data-table="([a-z_]+)"/g)].map((m) => m[1]);
    expect(used.length > 0 && used.every((t) => TABLES[t]), `${file}: a diagram names a table that is not in database.md: ${used.filter((t) => !TABLES[t])}`);
    const all = file.endsWith('.md')
      ? parseEr(text.match(/### 4\.4[\s\S]*?```mermaid\nerDiagram\n([\s\S]*?)```/)[1]).flatMap((e) => [e.a, e.b])
      : [...text.match(/aria-label="الجداول الثلاثون معاً[\s\S]*?<\/svg>/)[0].matchAll(/data-table="([a-z_]+)"/g)].map((m) => m[1]);
    expect(new Set(all).size === 30, `${file}: the diagram of all tables shows ${new Set(all).size}, expected 30`);
    const counts = `${rows.length} tables, ${sc.reduce((s, x) => s + Number(x[2]), 0)} screens, ${pk.length} packages, ${mods.length} modules, ${new Set(all).size} tables in the full diagram, ${new Set(used).size} distinct tables across diagrams`;
    console.log(`  ${file}: ${counts}`);
  };
  const mdText = read('docs/ar/structure.md'), htmlText = read('docs/ar/structure.html');
  checkFile('docs/ar/structure.md', mdTables(mdText), mdText);
  checkFile('docs/ar/structure.html', htmlTables(htmlText), htmlText);
  expect(!/cdn\.jsdelivr|unpkg|cdnjs|<script src/.test(htmlText), 'structure.html loads a script from outside');
  if (errors.length) { console.log(errors.map((e) => 'FAIL  ' + e).join('\n')); process.exit(1); }
  console.log('OK  structure.md and structure.html match the plan');
}

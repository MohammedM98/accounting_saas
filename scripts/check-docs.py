#!/usr/bin/env python3
"""Consistency test for the plan files in docs/.

Checks only the files that exist, so it can run from the first planning step.
Exit code 0 = consistent, 1 = at least one difference.
"""
import re
import sys
from decimal import Decimal, InvalidOperation
from pathlib import Path

DOCS = Path(__file__).resolve().parent.parent / "docs"

TABLES = """tenants users branches roles permissions sessions password_reset_tokens
audit_logs tenant_settings document_sequences attachments plans subscriptions
currencies exchange_rates fiscal_years periods accounts cost_centers
journal_entries journal_lines taxes
partners cash_accounts invoices invoice_items vouchers voucher_allocations
cheques cheque_events""".split()

SCREEN_GROUPS = {"S1": 14, "S2": 9, "S3": 19, "S4": 7, "S5": 7}
PACKAGES = [f"PK-{n:02d}" for n in range(13)]
# tables and screens per package, from section A7 of accounting-saas.md
PACKAGE_SIZES = {
    "PK-00": (0, 2), "PK-01": (6, 2), "PK-02": (2, 7), "PK-03": (3, 3),
    "PK-04": (4, 4), "PK-05": (3, 5), "PK-06": (3, 4), "PK-07": (3, 7),
    "PK-08": (4, 8), "PK-09": (0, 7), "PK-10": (2, 5), "PK-11": (0, 2),
    "PK-12": (0, 0),
}

errors = []


def read(name):
    path = DOCS / name
    return path.read_text(encoding="utf-8") if path.exists() else None


def expect(condition, message):
    if not condition:
        errors.append(message)


def headings(text, pattern):
    return re.findall(pattern, text, flags=re.M)


def ids(text, prefix, count):
    """Every id prefix-01..prefix-count is defined exactly once as a heading."""
    found = headings(text, rf"^#+\s+`?({prefix}-\d\d)\b")
    wanted = [f"{prefix}-{n:02d}" for n in range(1, count + 1)]
    return found, wanted


def section(text, number):
    """Body of '## n. ...' up to the next '## ' heading."""
    m = re.search(rf"^## {number}\..*?$(.*?)(?=^## |\Z)", text, flags=re.M | re.S)
    return m.group(1) if m else ""


def md_tables(text):
    """Each markdown table as (header cells, rows of cells)."""
    out, block = [], []
    for line in text.splitlines() + [""]:
        if line.startswith("|"):
            block.append([c.strip() for c in line.strip().strip("|").split("|")])
        elif block:
            if len(block) > 2:
                out.append((block[0], block[2:]))
            block = []
    return out


def amount(cell, where):
    cell = cell.replace("*", "").replace(",", "").strip()
    try:
        return Decimal(cell) if cell else Decimal(0)
    except InvalidOperation:
        errors.append(f"{where}: '{cell}' is not an amount")
        return Decimal(0)


def check_rules(text, conventions):
    """Brief ST-02 test: fields of every rule, error codes both ways, system keys, worked examples."""
    fields = ("Statement:", "Enforced in:", "Error:", "Test:", "Package:")
    blocks = re.split(r"^#+\s+`?((?:R|V|SB)-\d\d)\b.*$", text, flags=re.M)
    expect(len(blocks[1::2]) == 58, f"rules.md: {len(blocks[1::2])} rule blocks, expected 58")
    used = set()
    for code, body in zip(blocks[1::2], blocks[2::2]):
        body = re.split(r"^#{1,3}\s", body, flags=re.M)[0]
        lines = [l for l in body.splitlines() if l.strip()]
        for f in fields:
            hits = [l for l in lines if l.startswith(f)]
            expect(len(hits) == 1 and len(hits[0]) > len(f) + 3, f"rules.md: {code} needs one non-empty '{f}' line")
        expect(not code.startswith("SB") or any(l.startswith("Check:") for l in lines), f"rules.md: {code} needs a 'Check:' line")
        expect(any(re.match(r"Package:\s*PK-\d\d", l) for l in lines), f"rules.md: {code} 'Package:' does not name PK-nn")
        for l in lines:
            if l.startswith("Error:"):
                # a code is a backticked token after an HTTP status: "409 `a`" or "422 `a`, `b` or `c`"
                for group in re.findall(r"\b\d{3}\s+((?:`[a-z0-9_]+`(?:,\s*|\s+or\s+)?)+)", l):
                    used |= set(re.findall(r"`([a-z0-9_]+)`", group))
    listed = set()
    for header, rows in md_tables(section(text, 6)):
        if header and header[0] == "Code":
            listed |= {re.sub(r"`", "", r[0]) for r in rows}
    expect(listed, "rules.md: section 6 has no error-code table")
    expect(not used - listed, f"rules.md: codes used by rules but missing from section 6: {sorted(used - listed)}")
    expect(not listed - used, f"rules.md: codes in section 6 that no rule's 'Error:' line uses: {sorted(listed - used)}")
    c7 = re.search(r"^## C7\..*?(?=^## )", conventions, flags=re.M | re.S)
    keys = set(re.findall(r"`([a-z_]+)`", c7.group(0))) if c7 else set()
    expect(keys, "conventions.md: no system keys found in C7")
    for key in re.findall(r"system_key\s*=\s*'([a-z_]+)'", text):
        expect(key in keys, f"rules.md: system_key = '{key}' is not a system key of conventions C7")
    auto = section(text, 4)
    for header, rows in md_tables(auto):
        if "Account" in header:
            col = header.index("Account")
            for r in rows:
                for key in re.findall(r"`([a-z_]+)`", r[col] if col < len(r) else ""):
                    expect(key in keys, f"rules.md: section 4 names account `{key}`, which is not a system key of conventions C7")
    examples = re.split(r"^####\s+(Example \d+)\b.*$", auto, flags=re.M)
    expect(len(examples) >= 5, "rules.md: section 4 needs the two worked examples ('#### Example 1', '#### Example 2')")
    for name, body in zip(examples[1::2], examples[2::2]):
        found = [(h, rows) for h, rows in md_tables(body) if "Base debit" in h and "Base credit" in h]
        expect(len(found) == 1, f"rules.md: {name} needs one table with 'Base debit' and 'Base credit' columns")
        for header, rows in found:
            d, c = header.index("Base debit"), header.index("Base credit")
            short = [r for r in rows if len(r) != len(header)]
            expect(not short, f"rules.md: {name} has rows with the wrong number of cells")
            rows = [r for r in rows if len(r) == len(header)]
            is_total = lambda r: any("Total" in cell for cell in r)
            lines, total = [r for r in rows if not is_total(r)], [r for r in rows if is_total(r)]
            dr = sum(amount(r[d], name) for r in lines)
            cr = sum(amount(r[c], name) for r in lines)
            expect(dr == cr and dr > 0, f"rules.md: {name} does not balance ({dr} / {cr})")
            expect(len(total) == 1 and amount(total[0][d], name) == dr and amount(total[0][c], name) == cr,
                   f"rules.md: {name} total row differs from its lines")


SCREEN_META = ("Arabic title:", "Route:", "Kind:", "Who:", "Flow:")
SCREEN_PARTS = ("Layout", "Fields|Columns|Fields and columns", "Actions", "States", "API",
                "Filters, sorting, search, export", "Keyboard", "Acceptance examples")
ENDPOINT = re.compile(r"(\*\*)?`(GET|POST|PUT|PATCH|DELETE) (/[^`\s?]*)[^`]*`")
SEGMENT = re.compile(r"^(?:[a-z0-9]+(?:-[a-z0-9]+)*|\{[a-z_]+\})$")


def brief_screens():
    """(code, name, package) of the 56 screens, from the tables of brief ST-03."""
    brief = read("briefs/ST-03.md") or ""
    return {code: (name, pk) for code, name, pk in
            re.findall(r"^\|\s*(S\d-\d\d)\s*\|\s*(.+?)\s*\|\s*(PK-\d\d)\s*\|", brief, flags=re.M)}


def check_screens(group, text, ctx):
    """Brief ST-03 test: the screen format, and every name it uses exists in the plan files."""
    fixed = brief_screens()
    blocks = re.split(rf"^###\s+({group}-\d\d)\s+(.+?)\s*$", text, flags=re.M)
    for code, name, body in zip(blocks[1::3], blocks[2::3], blocks[3::3]):
        body = re.split(r"^#{1,3}\s", body, flags=re.M)[0]
        where = f"screens/{group}.md: {code}"
        want = fixed.get(code, (None, None))
        expect(name == want[0], f"{where} is named '{name}', brief ST-03 says '{want[0]}'")
        pk = re.search(r"^Package:\s*(PK-\d\d)", body, flags=re.M)
        expect(pk and pk.group(1) == want[1], f"{where} package differs from brief ST-03 ({want[1]})")
        for m in SCREEN_META:
            hits = re.findall(rf"^- {re.escape(m)}\s*(.+)$", body, flags=re.M)
            expect(len(hits) == 1 and len(hits[0]) > 2, f"{where} needs one non-empty '- {m}' line")
        parts = re.split(r"^####\s+(\d)\.\s+(.+?)\s*$", body, flags=re.M)
        got = [(n, t) for n, t in zip(parts[1::3], parts[2::3])]
        expect([n for n, _ in got] == [str(i) for i in range(1, 9)], f"{where} parts are {[n for n, _ in got]}, expected 1..8")
        for (n, title), part in zip(got, parts[3::3]):
            ok = re.fullmatch(SCREEN_PARTS[int(n) - 1], title) if n.isdigit() and 1 <= int(n) <= 8 else None
            expect(ok, f"{where} part {n} is '{title}', expected '{SCREEN_PARTS[int(n) - 1] if n.isdigit() and 1 <= int(n) <= 8 else '?'}'")
            expect(part.strip(), f"{where} part {n} is empty")
            if n == "2":
                fields = [(h, rows) for h, rows in md_tables(part) if "API field" in h]
                expect(fields, f"{where} part 2 has no table with an 'API field' column")
                for h, rows in fields:
                    col = h.index("API field")
                    for r in rows:
                        cell = r[col] if col < len(r) else ""
                        names = re.findall(r"`([^`]+)`", cell)
                        expect(names, f"{where} part 2: row '{r[0]}' has no API field in backticks")
                        rules_cell = r[h.index("Rules")] if "Rules" in h and h.index("Rules") < len(r) else ""
                        marked = re.search(r"calculated|input only|setting key", rules_cell)
                        for f in names:
                            if marked:
                                ctx["marked"].add(re.split(r"[.\[\]]+", f.strip("[]."))[-1])
                            last = re.split(r"[.\[\]]+", f.strip("[]."))[-1]
                            expect(last in ctx["columns"] or marked,
                                   f"{where}: API field `{f}` is not a column of database.md and not marked 'calculated', 'input only' or 'setting key'")
            if n == "3":
                for h, rows in md_tables(part):
                    for label in ("Ability", "Errors"):
                        if label not in h:
                            continue
                        col = h.index(label)
                        for r in rows:
                            for tok in re.findall(r"`([^`]+)`", r[col] if col < len(r) else ""):
                                known = ctx["abilities"] if label == "Ability" else ctx["codes"]
                                expect(tok in known, f"{where} part 3: {label.lower()} `{tok}` is not in "
                                       + ("conventions C5" if label == "Ability" else "rules.md section 6"))
            if n == "5":
                for line in part.splitlines():
                    # a name before " {" is a nested object (a relation), known from then on; names inside "{…} (calculated" are calculated
                    for group_ in re.findall(r"\{([^{}]*)\}\s*\(calculated", line):
                        ctx["marked"] |= set(re.findall(r"`([a-z_]+)`", group_))
                    ctx["marked"] |= set(re.findall(r"`([a-z_]+)`[^`]{0,40}\(calculated", line))
                    ctx["marked"] |= set(re.findall(r"`([a-z_]+)`\s*\{", line))
                    for tok in re.findall(r"`([a-z_]+)`(?!\s*\{)", line):
                        ctx["p5"].append((tok, where, line))
            if n == "8":
                lines = [l for l in part.splitlines() if l.startswith("- ")]
                expect(3 <= len(lines) <= 6, f"{where} has {len(lines)} acceptance examples, expected 3 to 6")
                expect(all(re.match(r"- Given .+ when .+ then .+", l) for l in lines),
                       f"{where}: every acceptance example reads 'Given … when … then …'")
                expect(any(re.search(r"refus|\b4\d\d\b", l) or set(re.findall(r"`([a-z_]+)`", l)) & ctx["codes"] for l in lines),
                       f"{where}: no acceptance example for a refused action")
        who = " ".join(re.findall(r"^- Who:(.+)$", body, flags=re.M))
        for tok in re.findall(r"`([a-z-]+\.[a-z]+)`", who):
            expect(tok in ctx["abilities"], f"{where} Who: ability `{tok}` is not in conventions C5")
    for code in re.findall(r"\b((?:R|V|SB)-\d\d)\b", text):
        expect(code in ctx["rule_ids"], f"screens/{group}.md names {code}, which is not in rules.md")
    expect(not re.search(r"\b\d+px\b|(?<![\w/&])#[0-9a-fA-F]{6}\b|\bfont-(?:family|size)\b", text),
           f"screens/{group}.md writes a colour, font or pixel size")
    for line in text.splitlines():
        for bold, method, path in ENDPOINT.findall(line):
            segs = path.strip("/").split("/")
            expect(path == "/sanctum/csrf-cookie" or (segs[:2] == ["api", "v1"] and len(segs) > 2 and all(SEGMENT.match(s) for s in segs[2:])),
                   f"screens/{group}.md: path {method} {path} does not follow conventions C4")
            (ctx["defined"] if bold else ctx["used"]).append((f"{method} {path}", group, line))


assert len(TABLES) == 30 and sum(SCREEN_GROUPS.values()) == 56

db = read("database.md")
if db is not None:
    found = headings(db, r"^###\s+`([a-z_]+)`")
    expect(sorted(found) == sorted(TABLES),
           f"database.md: table headings differ from the 30 tables: "
           f"missing {sorted(set(TABLES) - set(found))}, extra {sorted(set(found) - set(TABLES))}, "
           f"duplicates {sorted({t for t in found if found.count(t) > 1})}")
    # every table is assigned to exactly one package: a line "Package: PK-nn" under its heading
    owners = dict(re.findall(r"^###\s+`([a-z_]+)`\s*\n+Package:\s*(PK-\d\d)", db, flags=re.M))
    expect(set(owners) == set(found), f"database.md: tables without a 'Package: PK-nn' line: {sorted(set(found) - set(owners))}")
    for pk, (tables, _) in PACKAGE_SIZES.items():
        got = sum(1 for v in owners.values() if v == pk)
        expect(got == tables, f"database.md: {pk} owns {got} tables, section A7 says {tables}")
    # column tables: company tables carry tenant_id, no float, every *_id names an existing target
    GLOBAL_TABLES = {"tenants", "plans", "sessions", "password_reset_tokens"}
    parts = re.split(r"^###\s+`([a-z_]+)`\s*$", db, flags=re.M)
    for name, body in zip(parts[1::2], parts[2::2]):
        rows = re.findall(r"^\|\s*`([a-z0-9_]+)`\s*\|([^|]*)\|[^|]*\|[^|]*\|(.*)\|\s*$", body, flags=re.M)
        cols = {c: (typ, notes) for c, typ, notes in rows}
        expect(cols, f"database.md: {name} has no column table")
        expect(name in GLOBAL_TABLES or "tenant_id" in cols, f"database.md: {name} is company-owned but has no tenant_id")
        for col, (typ, notes) in cols.items():
            expect(not re.search(r"float|double", typ, re.I), f"database.md: {name}.{col} uses a float type")
            if col.endswith("_id") and col[:-3] + "_type" not in cols:
                targets = re.findall(r"→\s*`([a-z_]+)`", notes)
                expect(targets, f"database.md: {name}.{col} does not name its target table (write → `table` in Notes)")
                for target in targets:
                    expect(target in TABLES, f"database.md: {name}.{col} points at unknown table {target}")

rules = read("rules.md")
if rules is not None:
    for prefix, count in (("R", 12), ("V", 34), ("SB", 12)):
        found, wanted = ids(rules, prefix, count)
        expect(found == wanted, f"rules.md: {prefix} ids are {len(found)}, expected {prefix}-01..{prefix}-{count:02d} once each, in order")
    check_rules(rules, read("conventions.md") or "")

# screens: one file per group, docs/screens/S1.md ... S5.md
conv = read("conventions.md") or ""
c5 = re.search(r"^## C5\..*?(?=^## )", conv, flags=re.M | re.S)
screen_ctx = {
    "columns": set(re.findall(r"^\|\s*`([a-z0-9_]+)`\s*\|", db or "", flags=re.M)),
    "abilities": {a for h, rows in md_tables(c5.group(0) if c5 else "") for r in rows for a in re.findall(r"`([a-z-]+\.[a-z]+)`", r[0])},
    "codes": {re.sub(r"`", "", r[0]) for h, rows in md_tables(section(rules or "", 6)) if h and h[0] == "Code" for r in rows},
    "rule_ids": set(re.findall(r"^#+\s+`?((?:R|V|SB)-\d\d)\b", rules or "", flags=re.M)),
    "db_tokens": set(re.findall(r"`([a-z_]+)`", db or "")),
    "defined": [], "used": [], "marked": set(), "p5": [],
}
# words of the API shape itself (conventions C4), not database fields
API_WORDS = set("data meta page per_page total sort search format include xlsx pdf null file errors message".split())
screen_owners = []
for group, count in SCREEN_GROUPS.items():
    text = read(f"screens/{group}.md")
    if text is None:
        continue
    check_screens(group, text, screen_ctx)
    summary = read(f"ar/screens-{group}.md")
    expect(summary is not None, f"ar/screens-{group}.md: the Arabic summary of screens/{group}.md is missing")
    missing = [f"{group}-{n:02d}" for n in range(1, count + 1) if summary and f"{group}-{n:02d}" not in summary]
    expect(not missing, f"ar/screens-{group}.md: screens missing from the summary: {missing}")
    owners = re.findall(rf"^###\s+`?{group}-(\d\d)\b.*\n+Package:\s*(PK-\d\d)", text, flags=re.M)
    expect([n for n, _ in owners] == [f"{n:02d}" for n in range(1, count + 1)],
           f"screens/{group}.md: {len(owners)} screens with a 'Package:' line, expected {count} numbered in order")
    screen_owners += [p for _, p in owners]
# every field named in an API part exists in database.md, or is marked in a part 2, or says "(calculated" itself
known = screen_ctx["db_tokens"] | screen_ctx["marked"] | screen_ctx["codes"] | API_WORDS
for tok, where, line in screen_ctx["p5"]:
    expect(tok in known, f"{where} part 5: `{tok}` is not in database.md, not marked in a Fields table, and not '(calculated …)' in an API part")
# an endpoint is described once (in bold), and every other mention points at a description
defined = [e for e, _, _ in screen_ctx["defined"]]
expect(len(defined) == len(set(defined)), f"screens: endpoints described twice: {sorted({e for e in defined if defined.count(e) > 1})}")
for e, group, line in screen_ctx["used"]:
    later = [g for g in re.findall(r"\b(S\d)-\d\d\b", line) if not (DOCS / "screens" / f"{g}.md").exists()]
    expect(e in defined or later, f"screens/{group}.md: {e} is used but described nowhere (bold `{e}` in its first screen)")
if all((DOCS / "screens" / f"{g}.md").exists() for g in SCREEN_GROUPS):
    for pk, (_, count) in PACKAGE_SIZES.items():
        got = screen_owners.count(pk)
        expect(got == count, f"screens: {pk} owns {got} screens, section A7 says {count}")

# packages: one file per package, docs/packages/PK-nn.md (brief ST-04)
PACKAGE_FIELDS = ("Weeks", "Needs", "Tables", "Screens", "Rules first built here", "Delivers", "Out of this package")
PACKAGE_PARTS = ("Contract", "Acceptance examples", "Steps", "Gates", "Record", "Claims")
STEP_FIELDS = ("Does", "Files", "Test first", "Needs", "Done when")
ONE_STEP_STAGES = ("P1", "P5", "P7", "P8")
STEP = re.compile(r"^- \[[ x]\] `(PK-\d\d-P\d-\d\d)`\s+(\S.*)$")
table_owner = dict(re.findall(r"^###\s+`([a-z_]+)`\s*\n+Package:\s*(PK-\d\d)", db or "", flags=re.M))
rule_blocks = re.split(r"^#+\s+`?((?:R|V|SB)-\d\d)\b.*$", rules or "", flags=re.M)
rule_owner = {}
for code, body in zip(rule_blocks[1::2], rule_blocks[2::2]):
    m = re.search(r"^Package:\s*(PK-\d\d)", re.split(r"^#{1,3}\s", body, flags=re.M)[0], flags=re.M)
    if m:
        rule_owner[code] = m.group(1)
screen_owner = {}
for group in SCREEN_GROUPS:
    screen_owner.update(dict(re.findall(rf"^###\s+`?({group}-\d\d)\b.*\n+Package:\s*(PK-\d\d)", read(f"screens/{group}.md") or "", flags=re.M)))


def listed(cell):
    """Codes, screens and tables named in a header field; '—' is none."""
    return set(re.findall(r"`([a-z_]+)`", cell)) | set(re.findall(r"\b((?:R|V|SB)-\d\d|S\d-\d\d)\b", cell))


all_steps = []
for pk in PACKAGES:
    text = read(f"packages/{pk}.md")
    if text is None:
        continue
    where = f"packages/{pk}.md"
    expect(headings(text, r"^##\s+(PK-\d\d)\b") == [pk], f"{where}: must have exactly one heading '## {pk} ...'")
    head = re.split(r"^###\s", text, maxsplit=1, flags=re.M)[0]
    fields = {}
    for f in PACKAGE_FIELDS:
        hits = re.findall(rf"^- {re.escape(f)}:\s*(.+)$", head, flags=re.M)
        expect(len(hits) == 1 and hits[0].strip(), f"{where}: needs one non-empty '- {f}:' line under the heading")
        fields[f] = hits[0] if hits else ""
    for n in re.findall(r"PK-\d\d", fields["Needs"]):
        expect(n < pk, f"{where}: Needs {n}, which is not an earlier package")
    own_tables = {t for t, p in table_owner.items() if p == pk}
    own_screens = {s for s, p in screen_owner.items() if p == pk}
    own_rules = {r for r, p in rule_owner.items() if p == pk}
    expect(listed(fields["Tables"]) == own_tables, f"{where}: Tables line differs from database.md: {sorted(own_tables)}")
    expect(listed(fields["Screens"]) == own_screens, f"{where}: Screens line differs from the screen files: {sorted(own_screens)}")
    expect(listed(fields["Rules first built here"]) == own_rules, f"{where}: Rules line differs from rules.md: {sorted(own_rules)}")
    parts = re.split(r"^###\s+(\d)\.\s+(.+?)\s*$", text, flags=re.M)
    titles = [t for t in parts[2::3]]
    expect(titles[:6] == list(PACKAGE_PARTS) and parts[1::3][:6] == [str(n) for n in range(1, 7)], f"{where}: parts are {titles}, expected {list(PACKAGE_PARTS)} first, numbered 1 to 6")
    body = dict(zip(titles, parts[3::3]))
    examples = [l for l in body.get("Acceptance examples", "").splitlines() if l.startswith("- ")]
    expect(10 <= len(examples) <= 20, f"{where}: {len(examples)} acceptance examples, expected 10 to 20")
    expect(all(re.match(r"- Given .+ when .+ then .+", l) for l in examples), f"{where}: every acceptance example reads 'Given … when … then …'")
    gates = headings(body.get("Gates", ""), r"^####\s+(G\d)\b")
    expect(gates == [f"G{n}" for n in range(1, 8)], f"{where}: gates are {gates}, expected G1 to G7 once each, in order")
    # steps: under '#### Pn ...' stage headings, each with the five fields in order
    steps, stage = [], None
    lines = body.get("Steps", "").splitlines()
    for i, line in enumerate(lines):
        m = re.match(r"^####\s+(P\d)\b", line)
        if m:
            stage = m.group(1)
            continue
        m = STEP.match(line)
        if not m:
            expect(not re.match(r"^\s*[-*]\s+\[", line), f"{where}: step line not in the format '- [ ] `{pk}-Pn-nn` title': {line[:60]}")
            continue
        code = m.group(1)
        got = []
        for sub in lines[i + 1:]:
            if not sub.startswith("  - "):
                break
            got.append(re.match(r"  - ([A-Za-z ]+):\s*(.*)$", sub).groups() if re.match(r"  - ([A-Za-z ]+):", sub) else ("?", ""))
        expect([k for k, _ in got] == list(STEP_FIELDS) and all(v.strip() for _, v in got),
               f"{where}: {code} needs the five non-empty fields {list(STEP_FIELDS)} in order, has {[k for k, _ in got]}")
        expect(code.startswith(pk + "-"), f"{where}: {code} belongs to another package")
        expect(code[6:8] == stage, f"{where}: {code} sits under stage {stage}")
        needs = dict(got).get("Needs", "")
        named = re.findall(r"PK-\d\d-P\d-\d\d", needs)
        expect(named or needs.strip() == "—", f"{where}: {code} Needs names no step (write '—' for none)")
        for n in named:
            expect(n in all_steps or n in steps, f"{where}: {code} needs {n}, which is not a step written before it")
        steps.append(code)
    for s in ONE_STEP_STAGES:
        n = sum(1 for c in steps if c[6:8] == s)
        expect(n == 1, f"{where}: stage {s} has {n} steps, expected exactly one")
    missing = {f"P{n}" for n in range(1, 9)} - {c[6:8] for c in steps}
    expect(not missing, f"{where}: stages without a step: {sorted(missing)}")
    for s in {c[6:8] for c in steps}:
        nums = [c for c in steps if c[6:8] == s]
        expect(nums == sorted(nums), f"{where}: steps of {s} are not in number order")
    # claims: every table, screen and rule of the package claimed by exactly one step of it
    claims = []
    for h, rows in md_tables(body.get("Claims", "")):
        if h[:2] == ["Claimed", "Step"]:
            claims += [(r[0].replace("`", "").strip(), r[1].replace("`", "").strip()) for r in rows if len(r) >= 2]
    items = [c for c, _ in claims]
    expect(len(items) == len(set(items)), f"{where}: claimed twice: {sorted({c for c in items if items.count(c) > 1})}")
    expect(set(items) == own_tables | own_screens | own_rules,
           f"{where}: claims differ: unclaimed {sorted((own_tables | own_screens | own_rules) - set(items))}, "
           f"not of this package {sorted(set(items) - own_tables - own_screens - own_rules)}")
    for item, step in claims:
        expect(step in steps, f"{where}: {item} is claimed by {step}, which is not a step of this file")
    summary = read(f"ar/packages-{pk}.md")
    expect(summary is not None, f"ar/packages-{pk}.md: the Arabic summary of {where} is missing")
    absent = [c for c in steps if summary and c not in summary]
    expect(not absent, f"ar/packages-{pk}.md: steps missing from the summary: {absent}")
    all_steps += steps
expect(len(all_steps) == len(set(all_steps)), "packages: a step code is used twice")

# ui-prompts.md (brief ST-05): eleven prompts, each with the seven parts in order
UI_PROMPTS = ["UI-1", "UI-2", "UI-3", "UI-3B", "UI-4", "UI-S1", "UI-S2", "UI-S3", "UI-S4", "UI-S5", "UI-CHECK"]
UI_PARTS = ["Purpose", "Read first", "Build", "Rules", "States", "Check", "Hand back"]
SHARED = """PageHeader DataTable FilterBar FormField MoneyInput DateInput EntityPicker LinesEditor
TotalsPanel StatusBadge ConfirmDialog Toast StateBlock PrintLayout""".split()
prompts_text = read("ui-prompts.md")
if prompts_text is not None:
    found = headings(prompts_text, r"^### (UI-[0-9A-Z]+)\b")
    expect(found == UI_PROMPTS, f"ui-prompts.md: prompt headings {found}, expected {UI_PROMPTS}")
    blocks = dict(re.findall(r"^### (UI-[0-9A-Z]+)\b.*?$(.*?)(?=^### |^## |\Z)", prompts_text, flags=re.M | re.S))
    for p in UI_PROMPTS:
        parts = headings(blocks.get(p, ""), r"^#### (.+?)\s*$")
        expect(parts == UI_PARTS, f"ui-prompts.md {p}: parts {parts}, expected {UI_PARTS}")
    owners = {}
    for p in ["UI-3", "UI-S1", "UI-S2", "UI-S3", "UI-S4", "UI-S5"]:
        for code in set(re.findall(r"\b(S[1-5]-\d\d)\b", blocks.get(p, ""))):
            owners.setdefault(code, []).append(p)
    wanted = [f"{g}-{n:02d}" for g, c in SCREEN_GROUPS.items() for n in range(1, c + 1)]
    for code in wanted:
        expect(len(owners.get(code, [])) == 1, f"ui-prompts.md: {code} is named by {owners.get(code, [])}, expected exactly one of UI-3, UI-S1 … UI-S5")
    expect(set(owners) <= set(wanted), f"ui-prompts.md: unknown screen codes {sorted(set(owners) - set(wanted))}")
    for c in SHARED:
        expect(re.search(rf"`{c}`", blocks.get("UI-4", "")), f"ui-prompts.md UI-4: shared component `{c}` is not named")
    pk00_steps = set(re.findall(r"`(PK-00-P\d-\d\d)`", read("packages/PK-00.md") or ""))
    for p in ["UI-1", "UI-2", "UI-3", "UI-3B", "UI-4"]:
        named = set(re.findall(r"\b(PK-00-P\d-\d\d)\b", blocks.get(p, "")))
        expect(named and named <= pk00_steps, f"ui-prompts.md {p}: names no PK-00 step, or one that is not in PK-00.md: {sorted(named - pk00_steps)}")
    expect(not re.search(r"(?<![\w/&])#[0-9a-fA-F]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(", prompts_text),
           "ui-prompts.md writes a colour value (values live in UI-2's tokens)")
    expect(read("ar/ui-prompts.md") is not None, "ar/ui-prompts.md: the Arabic summary of ui-prompts.md is missing")

tests = read("tests.md")
if tests is not None and rules is not None:
    for prefix, count in (("R", 12), ("V", 34)):
        for n in range(1, count + 1):
            code = f"{prefix}-{n:02d}"
            expect(re.search(rf"\b{code}\b", tests), f"tests.md: no test named for {code}")

# plan review (brief ST-07): the checks of the whole plan that can be automated
METHODS = "GET|POST|PUT|PATCH|DELETE"


def endpoint_key(method, path):
    return f"{method} {re.sub(r'{[a-z_]+}', '{}', path.rstrip('/'))}"


def contract_endpoints(cell):
    """Endpoints of a contract row's first cell: `GET /api/v1/x`, `POST`, `PUT /api/v1/x/{id}`, and suffixes like `/bounce`."""
    out, methods, pending, last = [], [], [], None
    for tok in re.findall(r"`([^`]+)`", cell):
        m = re.fullmatch(rf"((?:(?:{METHODS}),?\s*)+)\s*(/\S*)?", tok)
        if m and not m.group(2):
            pending += re.findall(METHODS, m.group(1))  # `GET`, `POST`, `DELETE /x`: all three take the next path
        elif m:
            methods, pending, last = pending + re.findall(METHODS, m.group(1)), [], m.group(2)
            out += [endpoint_key(x, last) for x in methods]
        elif tok.startswith("/api/"):
            last = tok
            out += [endpoint_key(x, tok) for x in methods]
        elif tok.startswith("/") and last:
            parent = "/".join(last.split("/")[:-tok.count("/")])
            out += [endpoint_key(x, parent + tok) for x in methods]
    return [e for e in out if " /api/v1/" in e]


missing_plan = [f"packages/{pk}.md" for pk in PACKAGES if read(f"packages/{pk}.md") is None] + \
    [f"screens/{g}.md" for g in SCREEN_GROUPS if read(f"screens/{g}.md") is None]
expect(not missing_plan, f"plan files missing, so the plan-review checks cannot run: {missing_plan}")
if not missing_plan:
    contract, guarded = {}, set()
    for pk in PACKAGES:
        part = re.search(r"^### 1\. Contract(.*?)^### 2\.", read(f"packages/{pk}.md"), flags=re.M | re.S)
        expect(part, f"packages/{pk}.md: no '### 1. Contract' part")
        for line in (part.group(1) if part else "").splitlines():
            if not re.match(rf"^\| `({METHODS})", line):
                continue
            cells = [c.strip() for c in line.strip().strip("|").split("|")]
            again = bool(re.search(r"\((?:un)?changed", cells[0]))
            who = cells[1] if len(cells) > 1 else ""
            named_abilities = re.findall(r"`([a-z-]+\.[a-z]+)`", who)
            expect(named_abilities or re.search(r"public|signed in|platform owner|\bas PK-\d\d|of (?:the|its) document", who),
                   f"packages/{pk}.md: contract row {cells[0][:50]} names no ability of C5, nor public, signed in or platform owner")
            for a in named_abilities:
                expect(a in screen_ctx["abilities"], f"packages/{pk}.md: contract ability `{a}` is not in conventions C5")
                guarded.add(a)
            for e in contract_endpoints(cells[0]):
                contract.setdefault(e, []).append((pk, again))
    expect(not screen_ctx["abilities"] - guarded,
           f"conventions C5: abilities that guard no endpoint of any package contract: {sorted(screen_ctx['abilities'] - guarded)}")
    for e, rows in contract.items():
        first = sorted({pk for pk, again in rows if not again})
        expect(len(first) == 1, f"packages: {e} is introduced by {first or 'no package'}; one package introduces it, later ones write '(changed)'")
    named = {}
    for g in SCREEN_GROUPS:
        for method, path in re.findall(rf"`({METHODS}) (/api/v1/[^`\s?]*)", read(f"screens/{g}.md")):
            named.setdefault(endpoint_key(method, path), g)
    expect(not set(named) - set(contract), f"screens: endpoints in no package contract: {sorted(set(named) - set(contract))}")
    expect(not set(contract) - set(named), f"packages: contract endpoints no screen names: {sorted(set(contract) - set(named))}")
    all_screens = "".join(read(f"screens/{g}.md") for g in SCREEN_GROUPS)
    all_packages = "".join(read(f"packages/{pk}.md") for pk in PACKAGES)
    for code in sorted(screen_ctx["codes"]):
        expect(f"`{code}`" in all_screens, f"rules.md: error code `{code}` is handled by no screen file")
        expect(f"`{code}`" in all_packages, f"rules.md: error code `{code}` is built by no package file")
    # conventions C6: an amount column is flush right; no screen file says "end-aligned" (or "align to the end") for it
    for g in SCREEN_GROUPS:
        for line in read(f"screens/{g}.md").splitlines():
            if not re.search(r"[Ss]ettled in `ST-07`", line):
                expect(not re.search(r"end-aligned|align(?:s|ed)? to the end", line, flags=re.I),
                       f"screens/{g}.md says end-aligned, conventions C6 says flush right: {line[:70]}")
if tests is not None:
    sb_rows = {r[0].split()[0] for h, rows in md_tables(tests) if h and h[0] == "Item" for r in rows if r and r[0]}
    for n in range(1, 13):
        expect(f"SB-{n:02d}" in sb_rows, f"tests.md: no row naming the test of SB-{n:02d} in the security baseline table")

# decision numbers run 1..n, each once, so two steps that took the same number cannot both merge
# (scripts/next-decision.sh prints the next one)
decisions = read("decisions.md")
if decisions is not None:
    numbers = [int(n) for n in re.findall(r"^\| (\d+) \|", decisions, flags=re.M)]
    expect(numbers == list(range(1, len(numbers) + 1)),
           f"decisions.md: decision numbers must run 1..{len(numbers)} once each, in order; "
           f"repeated: {sorted({n for n in numbers if numbers.count(n) > 1})}, "
           f"missing: {sorted(set(range(1, max(numbers, default=0) + 1)) - set(numbers))}")

# links between the docs must point at files that exist
for path in DOCS.rglob("*.md"):
    for target in re.findall(r"\]\((?!https?:|#|mailto:)([^)#\s]+)", path.read_text(encoding="utf-8")):
        expect((path.parent / target).exists(), f"{path.relative_to(DOCS.parent)}: broken link to {target}")

checked = [str(p.relative_to(DOCS)) for p in sorted(DOCS.rglob("*.md")) if p.parent.name in ("screens", "packages") or p.name in ("database.md", "rules.md", "tests.md", "ui-prompts.md")]
checked = [c for c in checked if not c.startswith(("ar/", "briefs/"))]
if errors:
    print("\n".join(f"FAIL  {e}" for e in errors))
    sys.exit(1)
print(f"OK  docs consistent (checked: {', '.join(checked) or 'no detailed files yet'})")

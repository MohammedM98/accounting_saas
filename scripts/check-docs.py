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
screen_owners = []
for group, count in SCREEN_GROUPS.items():
    text = read(f"screens/{group}.md")
    if text is None:
        continue
    owners = re.findall(rf"^###\s+`?{group}-(\d\d)\b.*\n+Package:\s*(PK-\d\d)", text, flags=re.M)
    expect([n for n, _ in owners] == [f"{n:02d}" for n in range(1, count + 1)],
           f"screens/{group}.md: {len(owners)} screens with a 'Package:' line, expected {count} numbered in order")
    screen_owners += [p for _, p in owners]
if all((DOCS / "screens" / f"{g}.md").exists() for g in SCREEN_GROUPS):
    for pk, (_, count) in PACKAGE_SIZES.items():
        got = screen_owners.count(pk)
        expect(got == count, f"screens: {pk} owns {got} screens, section A7 says {count}")

# packages: one file per package, docs/packages/PK-nn.md
all_steps = []
for pk in PACKAGES:
    text = read(f"packages/{pk}.md")
    if text is None:
        continue
    expect(headings(text, r"^##\s+(PK-\d\d)\b") == [pk], f"packages/{pk}.md: must have exactly one heading '## {pk} ...'")
    steps = headings(text, r"^-\s+\[[ x]\]\s+`(PK-\d\d-P\d-\d\d)`")
    expect(steps, f"packages/{pk}.md: no steps written as '- [ ] `{pk}-P1-01` ...'")
    expect(all(s.startswith(pk) for s in steps), f"packages/{pk}.md: a step code belongs to another package")
    stages = {s[6:8] for s in steps}
    expect(stages >= {f"P{n}" for n in range(1, 9)} or not steps,
           f"packages/{pk}.md: stages without a step: {sorted({f'P{n}' for n in range(1, 9)} - stages)}")
    all_steps += steps
expect(len(all_steps) == len(set(all_steps)), "packages: a step code is used twice")

tests = read("tests.md")
if tests is not None and rules is not None:
    for prefix, count in (("R", 12), ("V", 34)):
        for n in range(1, count + 1):
            code = f"{prefix}-{n:02d}"
            expect(re.search(rf"\b{code}\b", tests), f"tests.md: no test named for {code}")

# links between the docs must point at files that exist
for path in DOCS.rglob("*.md"):
    for target in re.findall(r"\]\((?!https?:|#|mailto:)([^)#\s]+)", path.read_text(encoding="utf-8")):
        expect((path.parent / target).exists(), f"{path.relative_to(DOCS.parent)}: broken link to {target}")

checked = [str(p.relative_to(DOCS)) for p in sorted(DOCS.rglob("*.md")) if p.parent.name in ("screens", "packages") or p.name in ("database.md", "rules.md", "tests.md")]
checked = [c for c in checked if not c.startswith(("ar/", "briefs/"))]
if errors:
    print("\n".join(f"FAIL  {e}" for e in errors))
    sys.exit(1)
print(f"OK  docs consistent (checked: {', '.join(checked) or 'no detailed files yet'})")

#!/usr/bin/env python3
"""Build the owner's plan page, docs/plan-page.html, from the plan files.

    python3 scripts/build-plan-page.py          write docs/plan-page.html
    python3 scripts/build-plan-page.py --check  fail if docs/plan-page.html is not what the plan files give

Every count, week and state is read from docs/. The Arabic wording of the English-only
tables (phases B1, flows B11, done B7, milestones, ER relation names) is in the AR table
below, keyed by the exact English text: when the plan changes that text, the build stops
and names the sentence to translate, so the page never shows an old figure or sentence.
"""
import html
import math
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
DOCS = ROOT / "docs"
OUT = DOCS / "plan-page.html"


class PlanError(Exception):
    pass


def read(name):
    path = DOCS / name
    if not path.exists():
        raise PlanError(f"{name}: missing")
    return path.read_text(encoding="utf-8")


def need(cond, msg):
    if not cond:
        raise PlanError(msg)


def section(text, heading, name):
    """The text under the first heading line that starts with `heading`, up to the next heading of the same or higher level."""
    m = re.search(rf"^(#+) {re.escape(heading)}.*$", text, re.M)
    need(m, f"{name}: heading '{heading}' not found")
    level = len(m.group(1))
    rest = text[m.end():]
    end = re.search(rf"^#{{1,{level}}} ", rest, re.M)
    return rest[: end.start()] if end else rest


def table(text, name, what):
    """The first markdown table in `text`, as a list of rows of cells, header removed."""
    rows = []
    for line in text.splitlines():
        if line.startswith("|"):
            rows.append([c.strip() for c in line.strip().strip("|").split("|")])
        elif rows:
            break
    need(len(rows) > 2, f"{name}: table of {what} not found")
    return rows[2:]


def match(pattern, text, where, flags=0):
    m = re.search(pattern, text, flags)
    need(m, f"{where}: not found")
    return m


def plain(cell):
    return re.sub(r"\*\*|`", "", cell).strip()


def num(cell, where):
    m = re.fullmatch(r"\d+(?:\.\d+)?", plain(cell))
    need(m, f"{where}: '{cell}' is not a number")
    v = float(m.group(0))
    return int(v) if v.is_integer() else v


def weeks_range(cell, where):
    m = re.fullmatch(r"(\d+)(?:[–-](\d+))?", plain(cell))
    need(m, f"{where}: '{cell}' is not a week or a range of weeks")
    a = int(m.group(1))
    return a - 1, int(m.group(2) or a)


def esc(s):
    return html.escape(str(s), quote=True)


def inline(md):
    """Escape, then **bold** and `code`."""
    s = esc(md)
    s = re.sub(r"\*\*(.+?)\*\*", r"<strong>\1</strong>", s)
    s = re.sub(r"`([^`]+)`", r'<code dir="ltr">\1</code>', s)
    return re.sub(r"(?<![\w>-])((?:PK|ST)-[\w-]+)", r'<span class="nw" dir="ltr">\1</span>', s)


def fmt(v):
    return f"{v:g}"


# --------------------------------------------------------------------------- Arabic wording
AR = {
    # B1 phases
    "A Prepare": "أ · التحضير",
    "B Foundation": "ب · الأساس",
    "C Build": "ج · البناء",
    "D Launch": "د · الإطلاق",
    "E Operate": "هـ · التشغيل",
    "Decide, detail the plan files, set up tools and people": "القرارات، وتفصيل ملفات الخطة، وتجهيز الأدوات والأشخاص",
    "Package PK-00": "الحزمة PK-00",
    "Packages PK-01 to PK-11": "الحزم PK-01 إلى PK-11",
    "Package PK-12": "الحزمة PK-12",
    "Running, fixing, extending": "التشغيل والإصلاح والتوسعة",
    "Before week 1, about one week": "قبل الأسبوع 1، قرابة أسبوع",
    "Week 1": "الأسبوع 1",
    "Weeks 2 to 15": "الأسابيع 2 إلى 15",
    "Week 16": "الأسبوع 16",
    "After week 16": "بعد الأسبوع 16",
    "The start checklist in section B2 is ticked": "تُؤشَّر قائمة البدء في القسم B2",
    "You approve the design, and every push is checked automatically": "توافق على التصميم، وكل دفع يُفحص آلياً",
    "Every package has passed its seven gates": "كل حزمة اجتازت بواباتها السبع",
    "A pilot company has used it for a week with no accounting error": "شركة تجريبية استعملته أسبوعاً بلا خطأ محاسبي",
    "It does not end": "لا تنتهي",
    # B11 flows
    "Sign in": "الدخول",
    "New company setup": "إعداد شركة جديدة",
    "Sale to cash": "من البيع إلى التحصيل",
    "Purchase to payment": "من الشراء إلى الدفع",
    "Return": "المرتجع",
    "Accounting and month end": "المحاسبة ونهاية الشهر",
    "Login": "تسجيل الدخول",
    "two-factor code": "رمز التحقق بخطوتين",
    "dashboard": "لوحة التحكم",
    "Register": "تسجيل الشركة",
    "company settings": "إعدادات الشركة",
    "chart of accounts": "شجرة الحسابات",
    "fiscal year": "السنة المالية",
    "users": "المستخدمون",
    "import opening balances": "استيراد الأرصدة الافتتاحية",
    "Sales invoice": "فاتورة مبيعات",
    "approve": "اعتماد",
    "print": "طباعة",
    "receipt voucher against the invoice": "سند قبض على الفاتورة",
    "by cheque: deposit, then collect or bounce": "بشيك: إيداع، ثم تحصيل أو ارتجاع",
    "Purchase invoice": "فاتورة مشتريات",
    "payment voucher": "سند صرف",
    "Open the invoice": "فتح الفاتورة",
    "return form": "نموذج المرتجع",
    "Journal entry": "قيد يومية",
    "post": "ترحيل",
    "general ledger": "دفتر الأستاذ",
    "trial balance": "ميزان المراجعة",
    "lock the period": "إقفال الفترة",
    # B11 document states
    "Invoice": "فاتورة",
    "Voucher": "سند",
    "Cheque": "شيك",
    "Fiscal period": "فترة مالية",
    "Fiscal year": "سنة مالية",
    "Subscription": "اشتراك",
    "Draft": "مسودة",
    "posted": "مرحَّل",
    "reversed (by a new entry; a posted entry is never edited)": "معكوس (بقيد جديد؛ القيد المرحَّل لا يُعدَّل)",
    "approved": "معتمدة",
    "partially paid": "مدفوعة جزئياً",
    "paid; or cancelled by a return": "مدفوعة؛ أو ملغاة بمرتجع",
    "posted; undone only by a reversing voucher": "مرحَّل؛ لا يُلغى إلا بسند عاكس",
    "In hand": "في الصندوق",
    "deposited": "مودَع",
    "collected, or bounced": "محصَّل، أو مرتجع",
    "Open": "مفتوحة",
    "locked": "مقفلة",
    "closed": "مقفلة",
    "Trial": "تجريبي",
    "active": "نشط",
    "expired (read-only)": "منتهٍ (للقراءة فقط)",
    "suspended": "موقوف",
    # B7 done
    "A step": "الخطوة",
    "A screen": "الشاشة",
    "A package": "الحزمة",
    "Version 1": "الإصدار الأول",
    "Its tests pass, the checks are green, the accounting invariants still hold, its code is in the commit, and the plan is updated if a table or rule changed":
        "اختباراتها تنجح، والفحوص خضراء، وثوابت المحاسبة ما زالت صحيحة، وكودها في الـ commit، والخطة محدَّثة إن تغيّر جدول أو قاعدة",
    "It works on the real backend, has loading, empty and error states, works on desktop and phone in Arabic, and contains no calculation":
        "تعمل على الخادم الحقيقي، ولها حالات التحميل والفراغ والخطأ، وتعمل على الحاسوب والهاتف بالعربية، ولا حساب فيها",
    "Gates G1 to G7 pass, its own checks are ticked, and its record is filed":
        "البوابات G1 إلى G7 تنجح، وفحوصها مؤشَّرة، وسجلّها محفوظ",
    "All 13 packages are done, a backup has been restored on a fresh server, the nightly check is clean for a week of pilot use, and the legal and pricing items are ready":
        "الحزم الثلاث عشرة منجزة، ونسخة احتياطية استُعيدت على خادم جديد، والفحص الليلي نظيف طوال أسبوع التجربة، والأمور القانونية والأسعار جاهزة",
    # milestones (packages.md section 2)
    "M1 Foundation": "M1 الأساس",
    "M2 The books": "M2 الدفاتر",
    "M3 Daily work": "M3 العمل اليومي",
    "M4 Statements": "M4 القوائم",
    "M5 Launch": "M5 الإطلاق",
    "A company registers, adds users with roles, and nothing leaks between companies": "شركة تسجّل وتضيف مستخدمين بأدوار، ولا يتسرب شيء بين الشركات",
    "Manual entries, the ledger and a trial balance, signed off by the accountant": "قيود يدوية ودفتر الأستاذ وميزان مراجعة، يوقّع عليها المحاسب",
    "Invoices, vouchers and cheques, each posting its entry": "فواتير وسندات وشيكات، كل منها يرحّل قيده",
    "Income statement, balance sheet and tax report that tie together": "قائمة دخل وميزانية وتقرير ضريبة متطابقة",
    "A pilot company running its real books": "شركة تجريبية تدير دفاترها الحقيقية",
    # ER relation names (database.md section 6)
    "acts": "يقوم بـ", "allocated": "يُوزَّع", "bank": "البنك", "billed": "يُفوتَر", "carries": "يحمل",
    "closed_by": "يُقفل بـ", "configures": "يضبط", "contains": "يضم", "control_account": "حساب الذمم",
    "counter_account": "الحساب المقابل", "default_branch": "الفرع الافتراضي", "divided_into": "تُقسَم إلى",
    "drawn_by_or_to": "من الطرف أو إليه", "employs": "يوظّف", "given_to": "يُعطى لـ", "grants": "يمنح",
    "has": "له", "history": "تاريخه", "in": "بعملة", "input_tax": "ضريبة المشتريات", "ledger_of": "حسابه في الشجرة",
    "limits": "يحدّد", "numbers": "يرقّم", "output_tax": "ضريبة المبيعات", "parent_of": "أب لـ",
    "pays_or_receives": "يدفع أو يقبض", "posted_to": "يُرحَّل إليه", "posts": "يرحّل", "priced_by": "سعره من",
    "rated_by": "سعر صرفه", "records": "يسجّل", "resets_by_email": "استعادة بالبريد", "returned_by": "مرتجعه",
    "revenue_or_expense": "إيراد أو مصروف", "reverses": "يعكس", "settled_by": "يُسدَّد بـ", "signs_in": "يدخل",
    "stores": "يحفظ", "subledger": "دفتر الطرف", "subscribes": "يشترك", "tags": "يوسم", "taxed_by": "ضريبته",
    "through": "عبر", "uploads": "يرفع", "uses": "يستعمل",
}


def ar(en):
    need(en in AR, f"no Arabic wording for '{en}': add it to AR in scripts/build-plan-page.py")
    return AR[en]


# --------------------------------------------------------------------------- reading the plan
def load():
    plan = read("accounting-saas.md")
    pk_index = read("packages.md")
    ar_pk = read("ar/packages.md")
    steps_md = read("steps.md")
    ar_steps = read("ar/steps.md")
    review = read("ar/plan-review.md")
    db = read("database.md")
    ar_db = read("ar/database.md")
    d = {}

    # packages: plan A7 (tables, screens), index section 1 (steps, calendar), Arabic names, ticks in each file
    a7 = {r[0]: r for r in table(section(plan, "A7.", "accounting-saas.md"), "accounting-saas.md", "A7 packages") if r[0].startswith("PK-")}
    ar_names = {}
    for r in table(section(ar_pk, "الحزم الثلاث عشرة", "ar/packages.md"), "ar/packages.md", "packages"):
        m = re.match(r"(PK-\d\d) (.+)", plain(r[1]))
        if m:
            ar_names[m.group(1)] = m.group(2)
    est = {}
    for r in table(section(pk_index, "3.1", "packages.md"), "packages.md", "the calendar check"):
        if r[0].startswith("PK-"):
            est[r[0]] = (num(r[2], f"packages.md 3.1 {r[0]}"), num(r[7], f"packages.md 3.1 {r[0]}"))
    tables_of = {}
    for r in table(section(ar_db, "ترتيب الإنشاء", "ar/database.md"), "ar/database.md", "creation order"):
        m = re.match(r"(PK-\d\d)", r[0])
        if m:
            tables_of[m.group(1)] = re.findall(r"[a-z_]+", r[1].split("(")[0])
    pkgs, step_state = [], {}
    for r in table(section(pk_index, "1. The 13 packages", "packages.md"), "packages.md", "packages"):
        m = re.match(r"(PK-\d\d) (.+)", r[1])
        if not m:
            continue
        code = m.group(1)
        need(code in a7 and code in ar_names and code in est, f"{code}: missing from A7, ar/packages.md or packages.md 3.1")
        text = read(f"packages/{code}.md")
        steps = re.findall(r"^- \[([ x])\] `(" + code + r"-P\d-\d\d)`", text, re.M)
        ticks = [t for t, _ in steps]
        first_open = next((c for t, c in steps if t == " "), None)
        for t, c, nl in re.findall(r"^- \[([ x])\] `(" + code + r"-P\d-\d\d)`.*\n(?:  - (?!Needs:).*\n)*  - Needs:(.*)$", text, re.M):
            step_state[c] = (t == "x", re.findall(r"PK-\d\d-P\d-\d\d", nl))
        n_steps = num(r[5], f"packages.md {code}")
        need(len(ticks) == n_steps, f"packages/{code}.md: {len(ticks)} steps, packages.md says {n_steps}")
        n_tables = num(a7[code][3], f"A7 {code}")
        listed = tables_of.get(code, [])
        need(len(listed) == n_tables, f"{code}: A7 says {n_tables} tables, ar/database.md lists {len(listed)}")
        pkgs.append({
            "code": code, "name": ar_names[code], "weeks": num(a7[code][2], f"A7 {code}"),
            "cal": weeks_range(r[4], f"packages.md {code}"), "cal_text": plain(r[4]),
            "tables": n_tables, "table_names": listed, "screens": num(a7[code][4], f"A7 {code}"),
            "steps": n_steps, "done": ticks.count("x"), "est_end": est[code][1], "next": first_open,
        })
    need(len(pkgs) == 13, f"packages.md: {len(pkgs)} packages, expected 13")
    need(sum(p["steps"] for p in pkgs) == len(step_state), "packages: a step has no Needs line")
    # decision 89: a step can start when every step its Needs line names is ticked
    d["startable"] = [c for c, (done, needs) in step_state.items() if not done and all(step_state[n][0] for n in needs)]
    d["pkgs"] = pkgs
    tot = table(section(pk_index, "1. The 13 packages", "packages.md"), "packages.md", "packages")[-1]
    d["total_weeks"] = num(tot[3], "packages.md total weeks")
    d["total_steps"] = num(tot[5], "packages.md total steps")
    need(sum(p["steps"] for p in pkgs) == d["total_steps"], "packages.md: steps do not add up")
    d["total_tables"] = sum(p["tables"] for p in pkgs)
    d["total_screens"] = sum(p["screens"] for p in pkgs)

    # milestones and the accountant's reviews
    ms = []
    for r in table(section(pk_index, "2. Milestones", "packages.md"), "packages.md", "milestones"):
        ms.append({"name": ar(r[0]), "code": r[0].split()[0], "week": num(r[1], f"milestone {r[0]}"), "show": ar(r[3])})
    d["milestones"] = ms
    reviews, pilot = [], None
    for r in table(section(plan, "B6.", "accounting-saas.md"), "accounting-saas.md", "B6"):
        m = re.search(r"(PK-\d\d), week (\d+)", r[2])
        if m and r[1] == "Certified accountant":
            reviews.append((m.group(1), int(m.group(2))))
        elif m and r[1] == "Pilot company":
            pilot = int(m.group(2))
    need(len(reviews) == 3 and pilot, "accounting-saas.md B6: three accountant reviews and the pilot week expected")
    d["reviews"], d["pilot"] = reviews, pilot

    # the calendar estimate (packages.md 3.3)
    cal = section(pk_index, "3.3", "packages.md")
    paces = []
    for r in table(cal, "packages.md", "the estimate"):
        days = match(r"\d+", r[1], "packages.md 3.3 days").group(0)
        wks = match(r"\d+", r[2], "packages.md 3.3 weeks").group(0)
        pace = match(r"([\d.]+) steps", r[0], "packages.md 3.3 pace").group(1)
        paces.append({"pace": pace, "days": int(days), "weeks": int(wks), "assumed": r[0].startswith("**")})
    need(len(paces) == 3 and sum(p["assumed"] for p in paces) == 1, "packages.md 3.3: three paces, one of them assumed, expected")
    extras = section(pk_index, "3.2", "packages.md")
    for phrase in ("counts one full day", "Each review by the accountant adds one day", "adds five working days"):
        need(phrase in extras, f"packages.md 3.2: '{phrase}' changed; update the sentence on the extra days in build-plan-page.py")
    d["paces"] = paces
    d["est_weeks"] = next(p["weeks"] for p in paces if p["assumed"])
    d["est_ms"] = {m: int(w) for m, w in re.findall(r"(M\d)(?: at)? about week (\d+)", cal)}
    need(sorted(d["est_ms"]) == [f"M{i}" for i in range(1, 6)], "packages.md 3.3: the estimated week of each milestone not found")
    moved = re.search(r"would move to about weeks ([\d, and]+)", cal)
    need(moved, "packages.md 3.3: the moved review dates not found")
    d["moved"] = [int(x) for x in re.findall(r"\d+", moved.group(1))]
    need(len(d["moved"]) == 4, "packages.md 3.3: four moved dates expected")
    d["needed_per_day"] = num(table(section(pk_index, "3.1", "packages.md"), "packages.md", "3.1")[-1][4], "packages.md 3.1 total")
    d["planned_days"] = num(table(section(pk_index, "3.1", "packages.md"), "packages.md", "3.1")[-1][3], "packages.md 3.1 total")
    opts = re.findall(r"^\d+\. (.+)$", section(ar_pk, "فحص التقويم", "ar/packages.md"), re.M)
    need(len(opts) == 4, f"ar/packages.md: four calendar options expected, found {len(opts)}")
    d["options"] = opts

    # phases B1 and the current one (Phase A while a step of steps.md is open, then the owner's gate)
    phases = []
    for r in table(section(plan, "B1.", "accounting-saas.md"), "accounting-saas.md", "B1 phases"):
        phases.append({"letter": r[0][0], "name": ar(r[0]), "what": ar(r[1]), "when": ar(r[2]), "ends": ar(r[3])})
    need(len(phases) == 5, "accounting-saas.md B1: five phases expected")
    d["phases"] = phases
    st = re.findall(r"^- \[([ x])\] `(ST-\w+)`", steps_md, re.M)
    d["st_done"] = [s for t, s in st if t == "x"]
    d["st_open"] = [s for t, s in st if t == " "]
    d["st_total"] = len(st)

    # what the owner does in parallel (ar/steps.md)
    par = section(ar_steps, "ما تفعله أنت بالتوازي", "ar/steps.md")
    d["owner_tasks"] = [(t == "x", s) for t, s in re.findall(r"^- \[([ x])\] (.+)$", par, re.M)]
    need(d["owner_tasks"], "ar/steps.md: the owner's checklist not found")
    d["owner_extra"] = re.search(r"\*\*ما عليك فعله غير الأسئلة:\*\* (.+)", review)
    need(d["owner_extra"], "ar/plan-review.md: 'ما عليك فعله غير الأسئلة' not found")
    d["owner_extra"] = d["owner_extra"].group(1)

    # open questions (ar/plan-review.md)
    def questions(heading):
        body = section(review, heading, "ar/plan-review.md")
        qs = []
        for m in re.finditer(r"^(\d+)\. (.+?)(?=^\d+\. |\Z)", body, re.M | re.S):
            lines = m.group(2).strip().splitlines()
            opts = [re.sub(r"^\s*- ", "", l) for l in lines[1:] if re.match(r"\s+- ", l) and "الافتراض" not in l]
            default = next((re.sub(r"^\s*- ", "", l) for l in lines[1:] if "الافتراض" in l), None)
            qs.append({"n": int(m.group(1)), "text": lines[0], "options": opts, "default": default})
        return qs
    d["q_owner"] = questions("أسئلة للمالك")
    d["q_acc"] = questions("أسئلة للمحاسب")
    note = section(review, "أسئلة للمحاسب", "ar/plan-review.md").strip().split("\n\n")[0]
    need(not re.match(r"\d+\. ", note), "ar/plan-review.md: the note above the accountant's questions is missing")
    d["acc_note"] = note
    need(d["q_owner"] and d["q_acc"], "ar/plan-review.md: questions not found")
    need(re.match(r"\*\*.+?\*\*", d["q_owner"][0]["text"]) and "التقويم" in d["q_owner"][0]["text"], "ar/plan-review.md: question 1 is no longer the calendar")

    # tables, groups and the three ER diagrams (database.md)
    groups = {}
    for key, head in (("sys", "3. Tables: System"), ("acc", "4. Tables: Accounting"), ("trd", "5. Tables: Trade")):
        for t in re.findall(r"^### `([a-z_]+)`", section(db, head, "database.md"), re.M):
            groups[t] = key
    need(len(groups) == d["total_tables"], f"database.md: {len(groups)} tables, A7 says {d['total_tables']}")
    desc = {}
    for t, text in re.findall(r"^\| `([a-z_]+)` \| (.+?) \|$", ar_db, re.M):
        desc[t] = text
    missing = [t for t in groups if t not in desc]
    need(not missing, f"ar/database.md: no Arabic line for {missing}")
    d["groups"], d["desc"] = groups, desc
    ers = []
    for key, head in (("sys", "6.1"), ("acc", "6.2"), ("trd", "6.3")):
        body = section(db, head, "database.md")
        edges = []
        for a, l, line, r, b, label in re.findall(r"^\s+([a-z_]+) ([|}][|o]|[|o][|{])(--|\.\.)([|o][|{]|[|}][|o]) ([a-z_]+) : ([a-z_]+)$", body, re.M):
            need(a in groups and b in groups, f"database.md {head}: unknown table {a} or {b}")
            edges.append({"a": a, "b": b, "l": l, "r": r, "dashed": line == "..", "label": ar(label)})
        lines = re.findall(r"^\s+\S+ \S*(?:--|\.\.)\S* \S+", body, re.M)
        need(edges and len(edges) == len(lines), f"database.md {head}: {len(lines)} relation lines, {len(edges)} read; a relation is written in a form the page cannot draw")
        ers.append({"key": key, "edges": edges})
    d["ers"] = ers

    # flows and document states (B11), done (B7)
    b11 = section(plan, "B11.", "accounting-saas.md")
    flows = table(b11, "accounting-saas.md", "B11 flows")
    d["flows"] = [{"code": r[0].split()[0], "name": ar(r[0].split(" ", 1)[1]), "steps": [ar(s.strip()) for s in r[1].split("→")]} for r in flows]
    need(len(d["flows"]) == 6, "accounting-saas.md B11: six flows expected")
    need("**The life of each document**" in b11, "accounting-saas.md B11: 'The life of each document' not found")
    life = table(b11.split("**The life of each document**")[1], "accounting-saas.md", "B11 states")
    d["states"] = [{"doc": ar(r[0]), "steps": [ar(s.strip()) for s in r[1].split("→")]} for r in life]
    d["done"] = [(ar(r[0]), ar(r[1])) for r in table(section(plan, "B7.", "accounting-saas.md"), "accounting-saas.md", "B7")]
    return d


# --------------------------------------------------------------------------- drawing
def calendar_svg(d):
    pk = d["pkgs"]
    horizon = max(math.ceil(max(p["est_end"] for p in pk)), d["est_weeks"]) + 1
    label_w, W, row, top = 230, 1000, 34, 58
    plot = W - label_w - 20
    unit = plot / horizon
    H = top + len(pk) * row + 150

    def x(week):  # right to left: week 0 at the right edge of the plot
        return W - label_w - week * unit

    o = [f'<svg viewBox="0 0 {W} {H}" role="img" aria-label="التقويم: الحزم الثلاث عشرة على {d["total_weeks"]} أسبوعاً في الخطة، وتقدير قرابة {d["est_weeks"]} أسبوعاً بالوتيرة المفترضة" class="cal">']
    for w in range(0, horizon + 1):
        cls = "grid strong" if w in (d["total_weeks"], d["est_weeks"]) else "grid"
        o.append(f'<line class="{cls}" x1="{x(w):.1f}" y1="{top - 8}" x2="{x(w):.1f}" y2="{top + len(pk) * row}"/>')
        if w and (w % 2 == 0 or w in (d["total_weeks"], d["est_weeks"])):
            o.append(f'<text class="tick" x="{x(w):.1f}" y="{top - 14}" text-anchor="middle">{w}</text>')
    o.append(f'<text class="axis" x="{x(0):.1f}" y="{top - 34}" text-anchor="start">الأسبوع</text>')
    o.append(f'<text class="mark plan" x="{x(d["total_weeks"]) + 4:.1f}" y="{top - 34}" text-anchor="end">نهاية الخطة: {d["total_weeks"]}</text>')
    o.append(f'<text class="mark est" x="{x(d["est_weeks"]) + 4:.1f}" y="{top - 34}" text-anchor="end">التقدير: قرابة {d["est_weeks"]}</text>')
    prev = 0.0
    for i, p in enumerate(pk):
        y = top + i * row
        o.append(f'<text class="code" x="{W - 8}" y="{y + 22}" text-anchor="end">{p["code"]}</text>')
        o.append(f'<text class="pk" x="{W - 62}" y="{y + 22}" text-anchor="end">{esc(p["name"])}</text>')
        a, b = p["cal"]
        o.append(f'<rect class="bar plan" x="{x(b):.1f}" y="{y + 6}" width="{(b - a) * unit:.1f}" height="10" rx="2"><title>{p["code"]}: الأسابيع {p["cal_text"]} في الخطة</title></rect>')
        o.append(f'<rect class="bar est" x="{x(p["est_end"]):.1f}" y="{y + 19}" width="{(p["est_end"] - prev) * unit:.1f}" height="10" rx="2"><title>{p["code"]}: التقدير حتى الأسبوع {fmt(p["est_end"])}</title></rect>')
        prev = p["est_end"]
    yb = top + len(pk) * row + 24
    rows = [("المعالم في الخطة", yb), ("مراجعات المحاسب في الخطة", yb + 30), ("المعالم بالتقدير", yb + 66), ("مراجعات المحاسب بالتقدير", yb + 96)]
    for label, ry in rows:
        o.append(f'<text class="axis" x="{W - 8}" y="{ry + 4}" text-anchor="end">{label}</text>')
    for m in d["milestones"]:
        ew = d["est_ms"][m["code"]]
        for week, ry, cls, t in ((m["week"], rows[0][1], "plan", f'{m["name"]}: نهاية الأسبوع {m["week"]} في الخطة'),
                                 (ew, rows[2][1], "est", f'{m["name"]}: قرابة الأسبوع {ew} بالتقدير')):
            o.append(_diamond(x(week), ry - 7, cls, t))
            o.append(f'<text class="ms" x="{x(week) - 10:.1f}" y="{ry + 4}" text-anchor="end">{m["code"]}</text>')
    for (code, w), mw in zip(d["reviews"], d["moved"]):
        for week, ry, cls in ((w, rows[1][1], "plan"), (mw, rows[3][1], "est")):
            o.append(f'<circle class="rev {cls}" cx="{x(week):.1f}" cy="{ry}" r="5"><title>مراجعة المحاسب ({code}): الأسبوع {week}</title></circle>')
            o.append(f'<text class="ms" x="{x(week) - 9:.1f}" y="{ry + 4}" text-anchor="end">{code}</text>')
    o.append("</svg>")
    return "\n".join(o)


def _diamond(cx, cy, cls, title):
    return f'<path class="dia {cls}" d="M{cx:.1f} {cy - 7} l7 7 l-7 7 l-7 -7 z"><title>{esc(title)}</title></path>'


NODE_W, NODE_H, COL_GAP, ROW_GAP, SLOT = 168, 30, 120, 18, 16


def er_layout(edges):
    """Layered layout, right to left. A relation that spans several columns runs through
    reserved slots in the columns between, so it never crosses a table."""
    names = []
    for e in edges:
        for n in (e["a"], e["b"]):
            if n not in names:
                names.append(n)
    succ = {n: [] for n in names}
    for e in edges:
        if e["a"] != e["b"]:
            succ[e["a"]].append(e["b"])
    order, seen = [], set()

    def topo(n):
        seen.add(n)
        for s in succ[n]:
            if s not in seen:
                topo(s)
        order.append(n)

    for n in names:
        if n not in seen:
            topo(n)
    order.reverse()
    at = {n: i for i, n in enumerate(order)}
    rank = {n: 0 for n in names}
    for n in order:  # longest path; an edge against the order is a back edge and is ignored
        for s in succ[n]:
            if at[s] > at[n]:
                rank[s] = max(rank[s], rank[n] + 1)
    for n in names:  # a table that only points outward sits next to its nearest child
        if succ[n] and not any(e["b"] == n and e["a"] != n for e in edges):
            rank[n] = min(rank[s] for s in succ[n]) - 1
    low = min(rank.values())
    rank = {n: r - low for n, r in rank.items()}

    cols = {}
    for n in names:
        cols.setdefault(rank[n], []).append(n)
    chains = []  # (edge, [item ids from the lower rank to the higher])
    nb = {n: set() for n in names}
    for i, e in enumerate(edges):
        a, b = e["a"], e["b"]
        if a == b:
            chains.append((e, None))
            continue
        lo, hi = (a, b) if rank[a] <= rank[b] else (b, a)
        path = [lo]
        for r in range(rank[lo] + 1, rank[hi]):
            dummy = f"~{i}~{r}"
            rank[dummy] = r
            cols[r].append(dummy)
            nb[dummy] = set()
            path.append(dummy)
        path.append(hi)
        for u, v in zip(path, path[1:]):
            nb[u].add(v)
            nb[v].add(u)
        chains.append((e, path))
    for sweep in range(12):
        pos = {n: i for c in cols.values() for i, n in enumerate(c)}
        for r in (sorted(cols) if sweep % 2 == 0 else sorted(cols, reverse=True)):
            def bary(n):
                ref = [pos[m] for m in nb[n] if rank[m] != r]
                return sum(ref) / len(ref) if ref else pos[n]
            cols[r].sort(key=bary)
    size = lambda n: SLOT if n.startswith("~") else NODE_H + ROW_GAP
    H = max(sum(size(n) for n in c) for c in cols.values())
    W = len(cols) * NODE_W + (len(cols) - 1) * COL_GAP
    xy = {}
    for r, c in cols.items():
        y = (H - sum(size(n) for n in c)) / 2
        for n in c:
            x = W - (r + 1) * NODE_W - r * COL_GAP
            xy[n] = (x, y + (ROW_GAP / 2 if not n.startswith("~") else SLOT / 2))
            y += size(n)
    return names, rank, xy, W, H, chains


def _glyph(x, y, s, token):
    """Crow's-foot marks at the end (x, y) of a line that leaves the node in direction s (+1 right, -1 left)."""
    many, optional = ("{" in token or "}" in token), ("o" in token)
    o = []
    if many:
        o.append(f'<path class="card" d="M{x + s * 10:.1f} {y:.1f} L{x:.1f} {y - 6:.1f} M{x + s * 10:.1f} {y:.1f} L{x:.1f} {y + 6:.1f} M{x + s * 10:.1f} {y:.1f} L{x:.1f} {y:.1f}"/>')
    else:
        o.append(f'<line class="card" x1="{x + s * 7:.1f}" y1="{y - 6:.1f}" x2="{x + s * 7:.1f}" y2="{y + 6:.1f}"/>')
    if optional:
        o.append(f'<circle class="card hollow" cx="{x + s * 17:.1f}" cy="{y:.1f}" r="3.5"/>')
    else:
        o.append(f'<line class="card" x1="{x + s * 15:.1f}" y1="{y - 6:.1f}" x2="{x + s * 15:.1f}" y2="{y + 6:.1f}"/>')
    return "".join(o)


def er_svg(er, d, title):
    names, rank, xy, W, H, chains = er_layout(er["edges"])
    pad = 28
    # where each relation meets a table: spread the relations that meet one side
    sides = {}
    for e, path in chains:
        if path is None:
            continue
        lo, hi = path[0], path[-1]
        if rank[lo] == rank[hi]:
            ends = ((lo, "L", path[1] if len(path) > 2 else hi), (hi, "L", lo))
        else:  # lower rank is further right: it leaves by its left side
            ends = ((lo, "L", path[1]), (hi, "R", path[-2]))
        for k, (n, s, toward) in enumerate(ends):
            sides.setdefault((n, s), []).append((id(e), k, toward))
    attach = {}
    for (n, s), lst in sides.items():
        lst.sort(key=lambda t: xy[t[2]][1])
        for i, (eid, k, _) in enumerate(lst):
            attach[(eid, k)] = (xy[n][0] + (0 if s == "L" else NODE_W), xy[n][1] + NODE_H * (i + 1) / (len(lst) + 1), -1 if s == "L" else 1)
    o = [f'<svg viewBox="{-pad} {-pad} {W + 2 * pad} {H + 2 * pad}" width="{W + 2 * pad}" role="img" aria-label="{esc(title)}" class="er">']
    labels = []
    for e, path in chains:
        cls = "rel dashed" if e["dashed"] else "rel"
        tip = f'<title>{e["a"]} · {esc(e["label"])} · {e["b"]}</title>'
        if path is None:
            x0, y0 = xy[e["a"]][0] + 24, xy[e["a"]][1]
            o.append(f'<path class="{cls}" d="M{x0} {y0} c0 -20 40 -20 40 0">{tip}</path>')
            labels.append((x0 + 20, y0 - 20, e["label"]))
            continue
        x1, y1, s1 = attach[(id(e), 0)]
        x2, y2, s2 = attach[(id(e), 1)]
        if rank[path[0]] == rank[path[-1]]:
            bow = 44
            dpath = f"M{x1:.1f} {y1:.1f} C{x1 - bow:.1f} {y1:.1f} {x2 - bow:.1f} {y2:.1f} {x2:.1f} {y2:.1f}"
            labels.append((x1 - bow * 0.8, (y1 + y2) / 2, e["label"]))
        else:
            pts = [(x1, y1)]
            for dmy in path[1:-1]:
                dx, dy = xy[dmy][0], xy[dmy][1]
                pts += [(dx + NODE_W, dy), (dx, dy)]
            pts.append((x2, y2))
            seg = []
            for (ax, ay), (bx, by) in zip(pts[0::2], pts[1::2]):  # curves between columns, straight runs through slots
                k = (ax - bx) * 0.5
                seg.append(((ax, ay), (bx, by), f"C{ax - k:.1f} {ay:.1f} {bx + k:.1f} {by:.1f} {bx:.1f} {by:.1f}"))
            dpath = f"M{x1:.1f} {y1:.1f} " + " ".join((f"L{a[0]:.1f} {a[1]:.1f} " if i else "") + c for i, (a, b, c) in enumerate(seg))
            mid = seg[len(seg) // 2] if len(seg) % 2 else None
            if mid:
                (ax, ay), (bx, by), _ = mid
                labels.append(((ax + bx) / 2, (ay + by) / 2, e["label"]))
            else:
                dmy = path[len(path) // 2]
                labels.append((xy[dmy][0] + NODE_W / 2, xy[dmy][1] - 4, e["label"]))
        o.append(f'<path class="{cls}" d="{dpath}">{tip}</path>')
        lo_tok, hi_tok = (e["l"], e["r"]) if path[0] == e["a"] else (e["r"], e["l"])
        o.append(_glyph(x1, y1, s1, lo_tok))
        o.append(_glyph(x2, y2, s2, hi_tok))
    for n in names:
        x0, y0 = xy[n]
        home = d["groups"][n] == er["key"]
        cls = f'node {d["groups"][n]}' + ("" if home else " foreign")
        o.append(f'<g class="{cls}"><title>{n}: {esc(d["desc"][n])}</title><rect x="{x0}" y="{y0:.1f}" width="{NODE_W}" height="{NODE_H}" rx="4"/>'
                 f'<text x="{x0 + NODE_W / 2}" y="{y0 + 19.5:.1f}" text-anchor="middle">{n}</text></g>')
    placed = []
    for lx, ly, t in sorted(labels, key=lambda l: (round(l[0]), l[1])):
        w = len(t) * 6 + 6
        for dy in (0, -13, 13, -26, 26, -39, 39):  # nudge a label off one already placed
            box = (lx - w / 2, ly + dy - 7, lx + w / 2, ly + dy + 7)
            if not any(box[0] < q[2] and q[0] < box[2] and box[1] < q[3] and q[1] < box[3] for q in placed):
                break
        placed.append(box)
        o.append(f'<text class="rlab" x="{lx:.1f}" y="{ly + dy + 4:.1f}" text-anchor="middle">{esc(t)}</text>')
    o.append("</svg>")
    return "\n".join(o)


# --------------------------------------------------------------------------- the page
GROUP_AR = {"sys": "النظام", "acc": "المحاسبة", "trd": "التجارة"}

CSS = """
/* Layout: one reading column, a schedule sheet. Section index across the top, wide drawings in their own scrolling boxes. */
:root {
  --ground: #eef1ef; --panel: #ffffff; --tray: #e4e9e6;
  --ink: #17211d; --ink-2: #45524c; --ink-3: #5f6c66;
  --line: rgba(23, 33, 29, .14); --line-2: rgba(23, 33, 29, .3);
  --accent: #0d6650; --accent-soft: #d9ede6;
  --late: #a34a12; --late-soft: #f6e5d6;
  --sys: #35568a; --sys-soft: #e5ecf7; --acc: #0d6650; --acc-soft: #dcefe8; --trd: #8a5a12; --trd-soft: #f5ead8;
  --f-display: "Noto Kufi Arabic", "IBM Plex Sans Arabic", Tahoma, sans-serif;
  --f-body: "IBM Plex Sans Arabic", "Segoe UI", Tahoma, sans-serif;
  --f-mono: "IBM Plex Mono", ui-monospace, Menlo, Consolas, monospace;
}
@media (prefers-color-scheme: dark) { :root:not([data-theme="light"]) {
  --ground: #121815; --panel: #1a221e; --tray: #222c27;
  --ink: #e6ece9; --ink-2: #b4c0ba; --ink-3: #93a19a;
  --line: rgba(230, 236, 233, .13); --line-2: rgba(230, 236, 233, .3);
  --accent: #5cc4a4; --accent-soft: #1d3a31; --late: #f0a46a; --late-soft: #3d2a1b;
  --sys: #8fb0e6; --sys-soft: #1f2a3d; --acc: #5cc4a4; --acc-soft: #1d3a31; --trd: #e0b26a; --trd-soft: #3a2e1b;
  color-scheme: dark; } }
:root[data-theme="dark"] {
  --ground: #121815; --panel: #1a221e; --tray: #222c27;
  --ink: #e6ece9; --ink-2: #b4c0ba; --ink-3: #93a19a;
  --line: rgba(230, 236, 233, .13); --line-2: rgba(230, 236, 233, .3);
  --accent: #5cc4a4; --accent-soft: #1d3a31; --late: #f0a46a; --late-soft: #3d2a1b;
  --sys: #8fb0e6; --sys-soft: #1f2a3d; --acc: #5cc4a4; --acc-soft: #1d3a31; --trd: #e0b26a; --trd-soft: #3a2e1b;
  color-scheme: dark; }
* { box-sizing: border-box; }
body { background: var(--ground); color: var(--ink); font: 400 16px/1.75 var(--f-body); margin: 0; }
.wrap { max-width: 1040px; margin: 0 auto; padding-block: 0 72px;
  padding-left: max(16px, env(safe-area-inset-left, 0px)); padding-right: max(16px, env(safe-area-inset-right, 0px)); }
header.top { padding-block: 40px 20px; }
h1, h2, h3 { font-family: var(--f-display); font-weight: 600; text-wrap: balance; line-height: 1.4; margin: 0; }
h1 { font-size: clamp(26px, 4.4vw, 36px); }
h2 { font-size: 22px; }
h3 { font-size: 17px; }
p { margin: 0; max-width: 68ch; }
.lede { color: var(--ink-2); margin-top: 8px; }
.facts { display: flex; flex-wrap: wrap; gap: 8px 20px; margin-top: 16px; color: var(--ink-3); font-size: 14px; }
.facts b { color: var(--ink); font-weight: 600; font-variant-numeric: tabular-nums; }
nav.toc { position: sticky; top: env(safe-area-inset-top, 0px); z-index: 5; background: var(--ground); border-bottom: 1px solid var(--line);
  margin-bottom: 8px; overflow-x: auto; }
body::before { content: ""; position: fixed; inset: 0 0 auto; height: env(safe-area-inset-top, 0px); z-index: 10; background: var(--ground); }
nav.toc ol { display: flex; gap: 4px; list-style: none; margin: 0; padding: 6px 0; white-space: nowrap; }
nav.toc a { display: inline-block; padding: 8px 12px; border-radius: 6px; color: var(--ink-2); text-decoration: none; font-size: 14px; min-height: 40px; }
nav.toc a:hover { background: var(--tray); color: var(--ink); }
a:focus-visible, summary:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
section { padding-block: 36px 8px; display: grid; gap: 16px; scroll-margin-top: 64px; }
.sec-head { display: grid; gap: 4px; }
.sec-head p { color: var(--ink-2); }
.panel { background: var(--panel); border: 1px solid var(--line); border-radius: 8px; padding: 20px; min-width: 0; }
.status { display: grid; gap: 16px; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); }
.stat { display: grid; gap: 4px; align-content: start; }
.stat .k { color: var(--ink-3); font-size: 14px; }
.stat .v { font-family: var(--f-display); font-size: 20px; font-weight: 600; }
.stat .v.late { color: var(--late); }
.nw { white-space: nowrap; unicode-bidi: isolate; }
code { font-family: var(--f-mono); font-size: .88em; background: var(--tray); padding: 0 4px; border-radius: 4px; unicode-bidi: isolate; white-space: nowrap; }
.gap { display: grid; gap: 16px; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); }
.weeks { display: flex; align-items: baseline; gap: 10px; font-family: var(--f-display); }
.weeks .big { font-size: 44px; font-weight: 600; line-height: 1; font-variant-numeric: tabular-nums; }
.weeks.plan .big { color: var(--accent); } .weeks.est .big { color: var(--late); }
.q1 { border-inline-start: 3px solid var(--late); }
.opts { list-style: none; margin: 12px 0 0; padding: 0; display: grid; gap: 8px; }
.opts li { padding: 10px 12px; border: 1px solid var(--line); border-radius: 6px; }
.opts li.def { border-color: var(--accent); background: var(--accent-soft); }
.opts .tag { font-size: 13px; color: var(--accent); font-weight: 600; margin-inline-start: 8px; }
ol.qs { margin: 0; padding-inline-start: 28px; display: grid; gap: 12px; }
ol.qs li { padding-inline-start: 4px; }
ol.qs li::marker { font-variant-numeric: tabular-nums; color: var(--ink-3); }
details > summary { cursor: pointer; font-weight: 600; min-height: 44px; display: flex; align-items: center; }
.phases { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 0; }
.phases li { padding: 16px; border: 1px solid var(--line); background: var(--panel); display: grid; gap: 8px; align-content: start; min-width: 0; }
.phases li + li { border-inline-start: 0; }
.phases li:first-child { border-start-start-radius: 8px; border-end-start-radius: 8px; }
.phases li:last-child { border-start-end-radius: 8px; border-end-end-radius: 8px; }
.phases li.now { background: var(--accent-soft); border-color: var(--accent); box-shadow: inset 0 -3px 0 var(--accent); }
.phases .ph { font-family: var(--f-display); font-weight: 600; }
.phases .when { font-size: 13px; color: var(--ink-3); }
.phases .ends { font-size: 13px; color: var(--ink-2); }
.pill { display: inline-block; font-size: 12px; line-height: 1.6; padding: 0 8px; border-radius: 99px; border: 1px solid var(--line-2); color: var(--ink-2); white-space: nowrap; justify-self: start; }
.pill.now { background: var(--accent); border-color: var(--accent); color: var(--panel); }
.scroll { overflow-x: auto; -webkit-overflow-scrolling: touch; }
svg { display: block; height: auto; font-family: var(--f-body); direction: ltr; }
svg.cal { min-width: 820px; width: 100%; }
.cal .grid { stroke: var(--line); } .cal .grid.strong { stroke: var(--line-2); stroke-dasharray: 3 3; }
.cal .tick, .cal .ms { fill: var(--ink-3); font-size: 12px; font-variant-numeric: tabular-nums; }
.cal .axis { fill: var(--ink-3); font-size: 12px; }
.cal .mark { font-size: 12px; font-weight: 600; } .cal .mark.plan { fill: var(--accent); } .cal .mark.est { fill: var(--late); }
.cal .pk { fill: var(--ink); font-size: 13px; } .cal .code { font-family: var(--f-mono); fill: var(--ink-3); font-size: 12px; }
.cal .bar.plan, .cal .dia.plan, .cal .rev.plan { fill: var(--accent); }
.cal .bar.est, .cal .dia.est, .cal .rev.est { fill: var(--late); }
.cal .rev { stroke: var(--panel); stroke-width: 1.5; }
.legend { display: flex; flex-wrap: wrap; gap: 8px 20px; font-size: 13px; color: var(--ink-2); list-style: none; margin: 0; padding: 0; }
.legend i { display: inline-block; width: 18px; height: 8px; border-radius: 2px; margin-inline-end: 6px; vertical-align: middle; }
.legend i.plan { background: var(--accent); } .legend i.est { background: var(--late); }
.legend i.dia { width: 10px; height: 10px; transform: rotate(45deg); border-radius: 1px; background: var(--ink-3); }
.legend i.rev { width: 10px; height: 10px; border-radius: 50%; background: var(--ink-3); }
table { border-collapse: collapse; width: 100%; font-size: 15px; }
th, td { text-align: start; padding: 8px 10px; border-bottom: 1px solid var(--line); vertical-align: top; }
th { font-weight: 600; color: var(--ink-3); font-size: 13px; }
td.n, th.n { font-variant-numeric: tabular-nums; }
tr.assumed td { background: var(--late-soft); font-weight: 600; }
.pkgs { list-style: none; margin: 0; padding: 0; display: grid; gap: 0; background: var(--panel); border: 1px solid var(--line); border-radius: 8px; }
.pkgs li { display: grid; grid-template-columns: 76px minmax(0, 1fr) repeat(4, 74px) 110px; gap: 4px 12px; align-items: center; padding: 12px 16px; border-bottom: 1px solid var(--line); }
.pkgs li:last-child { border-bottom: 0; }
.pkgs li.head { color: var(--ink-3); font-size: 13px; font-weight: 600; }
.pkgs .code { font-family: var(--f-mono); font-size: 13px; color: var(--ink-3); direction: ltr; text-align: end; }
.pkgs .nm { display: grid; min-width: 0; }
.pkgs .tbl { font-family: var(--f-mono); font-size: 12px; color: var(--ink-3); direction: ltr; text-align: end; overflow-wrap: anywhere; }
.pkgs .c { font-variant-numeric: tabular-nums; }
.pkgs .c small { display: none; color: var(--ink-3); }
.pkgs li.total { font-weight: 600; }
.checks { list-style: none; margin: 0; padding: 0; display: grid; gap: 8px; }
.checks li { display: flex; gap: 12px; align-items: flex-start; padding: 12px 16px; background: var(--panel); border: 1px solid var(--line); border-radius: 8px; }
.box { flex: none; width: 20px; height: 20px; margin-top: 4px; border: 1.5px solid var(--line-2); border-radius: 4px; }
.box.on { background: var(--accent); border-color: var(--accent); }
figure { margin: 0; display: grid; gap: 10px; }
figcaption { color: var(--ink-2); font-size: 14px; }
.er { width: 100%; min-width: 680px; }
@media (min-width: 1400px) { .wide { margin-inline: -140px; } }
.er .rel { fill: none; stroke: var(--ink-3); stroke-width: 1.2; }
.er .rel.dashed { stroke-dasharray: 4 3; }
.er .card { fill: none; stroke: var(--ink-2); stroke-width: 1.2; }
.er .card.hollow { fill: var(--panel); }
.er .rlab { fill: var(--ink-2); font-size: 11.5px; paint-order: stroke; stroke: var(--panel); stroke-width: 4px; stroke-linejoin: round; }
.er .node rect { stroke-width: 1.2; }
.er .node text { font-family: var(--f-mono); font-size: 12.5px; fill: var(--ink); }
.er .node.sys rect { fill: var(--sys-soft); stroke: var(--sys); }
.er .node.acc rect { fill: var(--acc-soft); stroke: var(--acc); }
.er .node.trd rect { fill: var(--trd-soft); stroke: var(--trd); }
.er .node.foreign rect { stroke-dasharray: 4 3; fill: var(--panel); }
.tables { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 8px 20px; font-size: 14px; margin: 0; padding: 0; list-style: none; }
.tables li { min-width: 0; color: var(--ink-2); }
.tables code { color: var(--ink); }
.flow { display: grid; gap: 8px; }
.chain { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.chain li { font-size: 14px; }
.chain li + li::before { content: "←"; color: var(--ink-3); margin-inline-end: 8px; }
.chain span { display: inline-block; padding: 4px 10px; border: 1px solid var(--line-2); border-radius: 6px; background: var(--panel); }
.mslist { list-style: none; margin: 0; padding: 0; display: grid; gap: 8px; }
.mslist li { display: grid; grid-template-columns: 150px 210px minmax(0, 1fr); gap: 12px; }
.mslist .w { color: var(--ink-3); font-variant-numeric: tabular-nums; white-space: nowrap; }
@media (max-width: 760px) { .mslist li { grid-template-columns: 1fr; gap: 0; } }
.flows { display: grid; gap: 16px; grid-template-columns: repeat(auto-fit, minmax(min(100%, 460px), 1fr)); }
.flow h3 { display: flex; gap: 10px; align-items: baseline; }
.fcode { font-family: var(--f-mono); color: var(--accent); font-size: 14px; }
.states { display: grid; gap: 10px; }
.states .row { display: grid; grid-template-columns: 120px minmax(0, 1fr); gap: 12px; align-items: center; }
.done { display: grid; gap: 0; background: var(--panel); border: 1px solid var(--line); border-radius: 8px; }
.done div { display: grid; grid-template-columns: 140px minmax(0, 1fr); gap: 12px; padding: 16px; border-bottom: 1px solid var(--line); }
.done div:last-child { border-bottom: 0; }
.done b { font-family: var(--f-display); font-weight: 600; }
footer { color: var(--ink-3); font-size: 13px; padding-top: 40px; }
@media (max-width: 760px) {
  .phases { grid-template-columns: 1fr; }
  .phases li + li { border-inline-start: 1px solid var(--line); border-top: 0; }
  .phases li:first-child { border-radius: 8px 8px 0 0; } .phases li:last-child { border-radius: 0 0 8px 8px; }
  .pkgs li { grid-template-columns: repeat(4, minmax(0, 1fr)); }
  .pkgs li.head { display: none; }
  .pkgs .code { grid-column: 1 / -1; text-align: start; direction: rtl; }
  .pkgs .nm { grid-column: 1 / -1; }
  .pkgs .st { grid-column: 1 / -1; }
  .pkgs .c small { display: block; }
  .states .row, .done div { grid-template-columns: 1fr; gap: 4px; }
}
@media (prefers-reduced-motion: no-preference) { html { scroll-behavior: smooth; } }
"""


def state_of(p):
    if p["done"] == 0:
        return '<span class="pill">لم تبدأ</span>'
    if p["done"] == p["steps"]:
        return '<span class="pill now">مُغلقة</span>'
    return f'<span class="pill now">جارية {p["done"]}/{p["steps"]}</span>'


def render(d):
    pk = d["pkgs"]
    planning_done = not d["st_open"]
    # A until PK-00 starts, B during PK-00, C during PK-01 to PK-11, D during PK-12, E once it closes
    if not pk[0]["done"]:
        current = "A"
    elif pk[0]["done"] < pk[0]["steps"]:
        current = "B"
    elif pk[-1]["done"] == 0:
        current = "C"
    else:
        current = "D" if pk[-1]["done"] < pk[-1]["steps"] else "E"
    phase_now = next(p for p in d["phases"] if p["letter"] == current)
    q1 = d["q_owner"][0]
    started = [p for p in pk if 0 < p["done"]]
    cur = next((p for p in pk if p["done"] < p["steps"]), None)
    if not planning_done:
        where = f'خطوات التخطيط المنجزة {len(d["st_done"])} من {d["st_total"]}؛ الباقية: ' + "، ".join(f'<code dir="ltr">{s}</code>' for s in d["st_open"]) + "."
        nxt_head, nxt = "الخطوة التالية", f'<code dir="ltr">{d["st_open"][0]}</code> ثم موافقتك على الخطة'
    elif not started:
        where = "ملفات الخطة كلها مكتوبة ومتّسقة، وتنتظر موافقتك قبل أن يبدأ البناء."
        nxt_head, nxt = "موافقتك", f'موافقتك على الخطة، ثم أول خطوة بناء <code dir="ltr">{pk[0]["next"]}</code>'
    elif cur:
        where = f'البناء جارٍ: {cur["code"]} {esc(cur["name"])}، {cur["done"]} من {cur["steps"]} خطوة.'
        nxt_head, nxt = "الخطوات التي يمكن أن تبدأ", "، ".join(f'<code dir="ltr">{c}</code>' for c in d["startable"]) + " (حسب سطر Needs؛ البوابات تنتظر خادم التجربة)"
    else:
        where = "الحزم كلها مُغلقة: الإصدار الأول منجز."
        nxt_head, nxt = "التشغيل", "الفحص الليلي ومتابعة الأخطاء، وحزمة جديدة واحدة في كل مرة من القائمة اللاحقة."

    o = []
    w = o.append
    w('<title>خطة برنامج المحاسبة</title>')
    w('<meta name="claude:viewport-fit-sides" content="cover">')
    w('<!-- Generated by scripts/build-plan-page.py from the plan files in docs/. Do not edit by hand: change the plan and rebuild. -->')
    w('<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>')
    w('<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500&family=IBM+Plex+Sans+Arabic:wght@400;600&family=Noto+Kufi+Arabic:wght@600&display=swap">')
    w(f"<style>{CSS}</style>")
    w('<div class="wrap" lang="ar" dir="rtl">')
    w('<header class="top">')
    w('<h1>خطة برنامج المحاسبة</h1>')
    w(f'<p class="lede">الخطة كلها في صفحة واحدة: أين نحن، والمراحل، والتقويم، والحزم، وما تفعله أنت، والجداول، والمسارات، ومعنى "منجز". كل رقم هنا مقروء من ملفات الخطة في <code dir="ltr">docs/</code>.</p>')
    w(f'<div class="facts"><span><b>{len(pk)}</b> حزمة</span><span><b>{d["total_tables"]}</b> جدولاً</span><span><b>{d["total_screens"]}</b> شاشة</span><span><b>{d["total_steps"]}</b> خطوة بناء</span><span><b>{d["total_weeks"]}</b> أسبوعاً في الخطة</span></div>')
    w('</header>')
    toc = [("now", "أين نحن"), ("phases", "المراحل"), ("calendar", "التقويم"), ("packages", "الحزم"), ("owner", "ما تفعله أنت"), ("er", "الجداول"), ("flows", "المسارات"), ("done", "متى يكون منجزاً")]
    w('<nav class="toc" aria-label="أقسام الصفحة"><ol>' + "".join(f'<li><a href="#{k}">{t}</a></li>' for k, t in toc) + "</ol></nav>")

    # 1 where we are
    w('<section id="now"><div class="sec-head"><h2>أين نحن</h2></div>')
    w('<div class="panel status">')
    w(f'<div class="stat"><span class="k">المرحلة</span><span class="v">{phase_now["name"]}</span><span>{where}</span></div>')
    w(f'<div class="stat"><span class="k">التالي</span><span class="v">{nxt_head}</span><span>{nxt}</span></div>')
    w(f'<div class="stat"><span class="k">ينتظرك</span><span class="v">{len(d["q_owner"])} سؤالاً لك و{len(d["q_acc"])} للمحاسب</span><span>في <code dir="ltr">docs/ar/plan-review.md</code>. لكل سؤال افتراض يُبنى إن لم تُجب؛ اكتب رقم السؤال وجوابك فقط.</span></div>')
    w("</div>")
    # the calendar decision first
    q1_title = inline(re.sub(r"^\*\*|\*\*.*$", "", q1["text"]))
    w(f'<div class="panel q1"><h3>السؤال 1 · {q1_title}</h3>')
    w(f'<p class="lede">الخطة {d["total_weeks"]} أسبوعاً و{d["total_steps"]} خطوة، أي {fmt(d["needed_per_day"])} خطوة منتهية في كل يوم من {fmt(d["planned_days"])} يوم عمل بلا توقف. بالوتيرة المفترضة يحتاج الإصدار الأول قرابة {d["est_weeks"]} أسبوعاً. لم يُغيَّر التقويم في الخطة؛ القرار لك.</p>')
    w('<div class="gap" style="margin-top:16px">')
    w(f'<div class="weeks plan"><span class="big">{d["total_weeks"]}</span><span>أسبوعاً في الخطة</span></div>')
    w(f'<div class="weeks est"><span class="big">{d["est_weeks"]}</span><span>أسبوعاً تقريباً بالتقدير</span></div>')
    w("</div>")
    default_letter = re.search(r"\((.)\)", q1["default"] or "")
    w('<ul class="opts">')
    for op in q1["options"]:
        letter = re.match(r"\((.)\)", op)
        is_def = bool(letter and default_letter and letter.group(1) == default_letter.group(1))
        w(f'<li class="{"def" if is_def else ""}">{inline(op)}{"<span class=tag>الافتراض</span>" if is_def else ""}</li>')
    w("</ul></div>")
    w('<div class="panel"><h3>أسئلتك (1 إلى ' + str(d["q_owner"][-1]["n"]) + ')</h3><ol class="qs" style="margin-top:12px">')
    for q in d["q_owner"]:
        extra = "" if q["n"] != 1 else " (أعلاه)"
        body = q["text"] if q["n"] != 1 else re.match(r"\*\*.+?\*\*", q["text"]).group(0) + extra
        w(f'<li value="{q["n"]}">{inline(body)}</li>')
    w("</ol></div>")
    w(f'<details class="panel"><summary>أسئلة للمحاسب ({d["q_acc"][0]["n"]} إلى {d["q_acc"][-1]["n"]})</summary><p class="lede">{inline(d["acc_note"])}</p><ol class="qs" style="margin-top:12px">')
    for q in d["q_acc"]:
        w(f'<li value="{q["n"]}">{inline(q["text"])}</li>')
    w("</ol></details></section>")

    # 2 phases
    w('<section id="phases"><div class="sec-head"><h2>المراحل الخمس</h2><p>من مجلد فارغ إلى شركات مشتركة. المرحلة الحالية مُعلَّمة.</p></div><ol class="phases">')
    for p in d["phases"]:
        now = p["letter"] == current
        mark = ' aria-current="step"' if now else ""
        here = '<span class="pill now">نحن هنا</span>' if now else ""
        w(f'<li class="{"now" if now else ""}"{mark}><span class="ph">{p["name"]}</span>'
          f'{here}<span>{p["what"]}</span><span class="when">{p["when"]}</span><span class="ends">تنتهي حين: {p["ends"]}</span></li>')
    w("</ol></section>")

    # 3 calendar
    w(f'<section id="calendar"><div class="sec-head"><h2>التقويم</h2><p>كل حزمة بشريطين: الأسابيع في الخطة، ثم التقدير بالوتيرة المفترضة (حزمة تبدأ حين تنتهي التي قبلها). تحت الأشرطة المعالم الخمسة ومراجعات المحاسب الثلاث ({"، ".join(str(w_) for _, w_ in d["reviews"])}) في الحالتين.</p></div>')
    w('<figure class="panel"><ul class="legend"><li><i class="plan"></i>الخطة</li><li><i class="est"></i>التقدير</li><li><i class="dia"></i>معلم (M1 إلى M5)</li><li><i class="rev"></i>مراجعة المحاسب</li></ul>')
    w(f'<div class="scroll">{calendar_svg(d)}</div>')
    w(f'<figcaption>بالتقدير تنتقل المراجعات الثلاث إلى الأسابيع {"، ".join(str(x) for x in d["moved"][:3])} تقريباً، وأسبوع الشركات التجريبية من {d["pilot"]} إلى قرابة {d["moved"][3]}.</figcaption></figure>')
    w('<div class="panel"><h3>المعالم</h3><ul class="mslist" style="margin-top:12px">')
    for m in d["milestones"]:
        w(f'<li><b>{m["name"]}</b><span class="w">الأسبوع {m["week"]} · بالتقدير قرابة {d["est_ms"][m["code"]]}</span><span>{m["show"]}</span></li>')
    w("</ul></div>")
    w('<div class="panel"><h3>الوتائر</h3><div class="scroll"><table style="margin-top:8px"><thead><tr><th>الوتيرة</th><th class="n">أيام العمل</th><th class="n">الأسابيع</th></tr></thead><tbody>')
    for p in d["paces"]:
        tag = " (المفترضة)" if p["assumed"] else ""
        w(f'<tr class="{"assumed" if p["assumed"] else ""}"><td>{p["pace"]} خطوة في اليوم{tag}</td><td class="n">قرابة {p["days"]}</td><td class="n">قرابة {p["weeks"]}</td></tr>')
    w("</tbody></table></div>")
    w('<p class="lede" style="margin-top:12px">فوق الخطوات: يوم كامل لكل خطوة بوابات، ويوم لكل مراجعة من المحاسب، وخمسة أيام لأسبوع التجربة.</p></div>')
    w('<div class="panel"><h3>الطرق الأربع</h3><ol class="qs" style="margin-top:12px">' + "".join(f"<li>{inline(x)}</li>" for x in d["options"]) + "</ol></div></section>")

    # 4 packages
    w(f'<section id="packages"><div class="sec-head"><h2>الحزم ({len(pk)})</h2><p>تبدأ كل خطوة حين تُؤشَّر الخطوات التي يذكرها سطر Needs فيها؛ والبوابات والإغلاقات تصطف بترتيب الحزم (القرار 89). الحالة من الخطوات المؤشَّرة في ملف كل حزمة.</p></div><ul class="pkgs">')
    w('<li class="head"><span>الحزمة</span><span>الاسم والجداول</span><span>أسابيع</span><span>جداول</span><span>شاشات</span><span>خطوات</span><span>الحالة</span></li>')
    for p in pk:
        tbl = " ".join(p["table_names"]) or "—"
        w(f'<li><span class="code">{p["code"]}</span><span class="nm"><span>{esc(p["name"])}</span><span class="tbl">{tbl}</span></span>'
          f'<span class="c"><small>أسابيع</small>{fmt(p["weeks"])}</span><span class="c"><small>جداول</small>{p["tables"]}</span>'
          f'<span class="c"><small>شاشات</small>{p["screens"]}</span><span class="c"><small>خطوات</small>{p["steps"]}</span><span class="st">{state_of(p)}</span></li>')
    w(f'<li class="total"><span class="code"></span><span class="nm">المجموع</span><span class="c"><small>أسابيع</small>{d["total_weeks"]}</span><span class="c"><small>جداول</small>{d["total_tables"]}</span>'
      f'<span class="c"><small>شاشات</small>{d["total_screens"]}</span><span class="c"><small>خطوات</small>{d["total_steps"]}</span><span></span></li>')
    w("</ul></section>")

    # 5 owner checklist
    w('<section id="owner"><div class="sec-head"><h2>ما تفعله أنت بالتوازي</h2><p>من <code dir="ltr">docs/ar/steps.md</code>. لا يكتبها أحد عنك.</p></div><ul class="checks">')
    for on, t in d["owner_tasks"]:
        w(f'<li><span class="box{" on" if on else ""}" role="img" aria-label="{"منجز" if on else "غير منجز"}"></span><span>{inline(t)}</span></li>')
    w(f'</ul><p class="lede">ومن مراجعة الخطة: {inline(d["owner_extra"])}</p></section>')

    # 6 ER diagrams
    w(f'<section id="er"><div class="sec-head"><h2>الجداول ({d["total_tables"]}) وعلاقاتها</h2><p>ثلاثة مخططات من <code dir="ltr">docs/database.md</code>. الجدول الأب على اليمين. الطرف المتشعّب يعني "كثير"، والخط "واحد"، والدائرة "اختياري". الجدول المتقطّع من مجموعة أخرى.</p></div>')
    for er in d["ers"]:
        g = er["key"]
        home = [t for t, k in d["groups"].items() if k == g]
        title = f'مخطط علاقات جداول {GROUP_AR[g]}'
        w(f'<figure class="panel wide"><h3>{GROUP_AR[g]} ({len(home)} جدولاً)</h3><div class="scroll">{er_svg(er, d, title)}</div>')
        w('<ul class="tables">' + "".join(f'<li><code dir="ltr">{t}</code> {esc(d["desc"][t])}</li>' for t in home) + "</ul></figure>")
    w("</section>")

    # 7 flows
    w('<section id="flows"><div class="sec-head"><h2>المسارات الست</h2><p>ما يفعله المستخدمون في البرنامج. الجولة اليدوية في كل حزمة تتبعها.</p></div><div class="flows">')
    for f in d["flows"]:
        w(f'<div class="panel flow"><h3><span class="fcode" dir="ltr">{f["code"]}</span>{f["name"]}</h3><ol class="chain">'
          + "".join(f"<li><span>{esc(s)}</span></li>" for s in f["steps"]) + "</ol></div>")
    w('</div><div class="panel states"><h3>حياة كل مستند</h3>')
    for s in d["states"]:
        w(f'<div class="row"><b>{s["doc"]}</b><ol class="chain">' + "".join(f"<li><span>{esc(x)}</span></li>" for x in s["steps"]) + "</ol></div>")
    w("</div></section>")

    # 8 done
    w('<section id="done"><div class="sec-head"><h2>متى يكون الشيء منجزاً</h2><p>من القسم B7 من الخطة.</p></div><div class="done">')
    for k, v in d["done"]:
        w(f"<div><b>{k}</b><span>{v}</span></div>")
    w("</div></section>")
    w('<footer>تُبنى هذه الصفحة بالأمر <code dir="ltr">python3 scripts/build-plan-page.py</code> من ملفات الخطة، ولا تُعدَّل باليد.</footer>')
    w("</div>")
    return "\n".join(o) + "\n"


def main():
    try:
        page = render(load())
    except PlanError as e:
        print(f"FAIL plan page: {e}")
        return 1
    if "--check" in sys.argv:
        if not OUT.exists() or OUT.read_text(encoding="utf-8") != page:
            print("FAIL plan page: docs/plan-page.html is not what the plan files give; run python3 scripts/build-plan-page.py")
            return 1
        print("OK  plan page: docs/plan-page.html matches the plan files")
        return 0
    OUT.write_text(page, encoding="utf-8")
    print(f"wrote {OUT.relative_to(ROOT)}")
    return 0


if __name__ == "__main__":
    sys.exit(main())

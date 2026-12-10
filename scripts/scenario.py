#!/usr/bin/env python3
"""The hand-calculated scenario of brief ST-06.

  python3 scripts/scenario.py json    calculate the scenario in Python and write docs/scenario.json
  python3 scripts/scenario.py xlsx    write docs/scenario.xlsx with formulas only (recalculate it with LibreOffice after)
  python3 scripts/scenario.py check   recalculate in Python, compare with docs/scenario.json and with the
                                      values LibreOffice cached in docs/scenario.xlsx; exit 1 on any difference

The Python calculation never reads the workbook; the workbook never holds a typed result.
Both start from the inputs below, which are the brief's event table.
"""
import json
import sys
from datetime import date
from decimal import ROUND_HALF_UP, Decimal
from pathlib import Path

DOCS = Path(__file__).resolve().parent.parent / "docs"
JSON_PATH, XLSX_PATH = DOCS / "scenario.json", DOCS / "scenario.xlsx"
D = Decimal
CENT = D("0.01")

# ---------------------------------------------------------------- inputs (brief ST-06, the event table)

AS_OF = date(2027, 1, 31)
QTY = {2: 1, 3: 15, 4: 1, 5: 1}  # quantity of the one line of each invoice
VAT = D("16")
# code: (Arabic name, type, system key, currency limit, added to the seeded chart of PK-04)
ACCOUNTS = {
    1101: ("الصندوق الرئيسي", "asset", None, "ILS", False),
    1102: ("ذمم العملاء", "asset", "receivables", None, False),
    1103: ("شيكات في الصندوق", "asset", "notes_receivable", None, False),
    1104: ("شيكات تحت التحصيل", "asset", "cheques_under_collection", None, False),
    1105: ("ضريبة المدخلات", "asset", "vat_input", None, False),
    1111: ("بنك فلسطين - دولار", "asset", None, "USD", True),
    1112: ("بنك فلسطين - شيكل", "asset", None, "ILS", True),
    2101: ("ذمم الموردين", "liability", "payables", None, False),
    2103: ("ضريبة المخرجات", "liability", "vat_output", None, False),
    3101: ("رأس المال", "equity", None, None, False),
    4101: ("المبيعات", "revenue", None, None, False),
    4201: ("فروق العملة", "revenue", "fx_gain_loss", None, False),
    5101: ("المشتريات", "expense", None, None, False),
    5202: ("الإيجار", "expense", None, None, False),
}
PARTNERS = {
    "A": {"code": "C-001", "name_ar": "العميل أ", "kind": "customer", "currency": "ILS", "control": 1102},
    "B": {"code": "C-002", "name_ar": "العميل ب", "kind": "customer", "currency": "USD", "control": 1102},
    "X": {"code": "S-001", "name_ar": "المورد س", "kind": "supplier", "currency": "ILS", "control": 2101},
}
CASH_ACCOUNTS = [
    {"name_ar": "الصندوق الرئيسي", "type": "cash", "currency": "ILS", "account": 1101},
    {"name_ar": "بنك فلسطين - شيكل", "type": "bank", "currency": "ILS", "account": 1112},
    {"name_ar": "بنك فلسطين - دولار", "type": "bank", "currency": "USD", "account": 1111},
]
RATES = [("USD", date(2027, 1, 8), D("3.70")), ("USD", date(2027, 1, 26), D("3.75"))]
OPENING = [(1101, None, D("10000"), D(0)), (1112, None, D("50000"), D(0)), (1102, "A", D("5000"), D(0)),
           (2101, "X", D(0), D("8000")), (3101, None, D(0), D("57000"))]
# no, date, text, document, partner, currency, rate, amount, VAT %, second date
EVENTS = [
    (1, date(2027, 1, 1), "Opening balances (table below)", "opening entry", None, "ILS", D(1), None, None, None),
    (2, date(2027, 1, 3), "Purchase invoice from X: purchases + VAT", "PI-2027-00001", "X", "ILS", D(1), D("20000"), VAT, None),
    (3, date(2027, 1, 5), "Sales invoice to A: sales + VAT (one line, 15 × 2,000.00)", "SI-2027-00001", "A", "ILS", D(1), D("30000"), VAT, None),
    (4, date(2027, 1, 8), "Sales invoice to B in USD: + VAT", "SI-2027-00002", "B", "USD", D("3.70"), D("1000"), VAT, None),
    (5, date(2027, 1, 10), "Sales return from A against event 3: + VAT (1 × 2,000.00 of its line)", "SR-2027-00001", "A", "ILS", D(1), D("2000"), VAT, None),
    (6, date(2027, 1, 12), "Cash receipt from A on his opening balance", "RV-2027-00001", "A", "ILS", D(1), D("5000"), None, None),
    (7, date(2027, 1, 14), "Receipt from A by cheque CHQ-1 against SI-2027-00001", "RV-2027-00002", "A", "ILS", D(1), D("20000"), None, None),
    (8, date(2027, 1, 15), "CHQ-1 deposited in the ILS bank", "CHQ-1 deposited", "A", "ILS", D(1), "=7", None, None),
    (9, date(2027, 1, 18), "CHQ-1 collected", "CHQ-1 collected", "A", "ILS", D(1), "=7", None, None),
    (10, date(2027, 1, 19), "Receipt from A by cheque CHQ-2 against SI-2027-00001; deposited on the second date",
     "RV-2027-00003", "A", "ILS", D(1), D("10000"), None, date(2027, 1, 20)),
    (11, date(2027, 1, 22), "CHQ-2 bounces", "CHQ-2 bounced", "A", "ILS", D(1), "=10", None, None),
    (12, date(2027, 1, 24), "Payment to X by bank transfer against PI-2027-00001", "PV-2027-00001", "X", "ILS", D(1), D("15000"), None, None),
    (13, date(2027, 1, 26), "Receipt from B into the USD bank against SI-2027-00002", "RV-2027-00004", "B", "USD", D("3.75"), D("1160"), None, None),
    (14, date(2027, 1, 28), "Manual entry: rent paid from the ILS bank", "manual entry", None, "ILS", D(1), D("3000"), None, None),
    (15, date(2027, 1, 31), "January locked; then a manual entry dated 30/01 (rent 100.00 from the ILS bank) is refused",
     "period lock", None, "ILS", D(1), D("100"), None, date(2027, 1, 30)),
]
CHEQUES = [("CHQ-1", 7, 8, 9, "collected"), ("CHQ-2", 10, 10, 11, "bounced")]  # number, received, deposited, final event, status


def r2(x):
    return D(x).quantize(CENT, rounding=ROUND_HALF_UP)


def s4(x):
    return f"{D(x):.4f}"


def ev(n):
    return EVENTS[n - 1]


def amount(n):
    a = ev(n)[7]
    return amount(int(a[1:])) if isinstance(a, str) else a


# ---------------------------------------------------------------- the Python calculation

def calculate():
    entries = []

    def post(event, day, etype, source, lines):
        out = []
        for acc, partner, cur, rate, dr, cr in lines:
            out.append({"account": acc, "partner": PARTNERS[partner]["code"] if partner else None, "currency": cur,
                        "rate": rate, "debit": r2(dr), "credit": r2(cr),
                        "base_debit": r2(r2(dr) * rate), "base_credit": r2(r2(cr) * rate)})
        bd, bc = sum(l["base_debit"] for l in out), sum(l["base_credit"] for l in out)
        if bd != bc or bd <= 0:
            raise SystemExit(f"event {event}: entry does not balance ({bd} / {bc})")
        entries.append({"number": f"JV-2027-{len(entries) + 1:05d}", "date": day, "type": etype, "event": event,
                        "source": source, "lines": out, "total": bd})

    one = D(1)
    post(1, ev(1)[1], "opening", None, [(a, p, "ILS", one, d, c) for a, p, d, c in OPENING])
    invoices = {}
    for n in (2, 3, 4, 5):
        _, day, _, number, p, cur, rate, net, vat, _ = ev(n)
        tax = r2(net * vat / 100)
        total = r2(net) + tax
        invoices[number] = {"number": number, "type": {2: "purchase", 3: "sales", 4: "sales", 5: "sales_return"}[n],
                            "date": day, "partner": PARTNERS[p]["code"], "currency": cur, "rate": rate,
                            "subtotal": r2(net), "tax_total": tax, "total": total, "base_total": r2(total * rate),
                            "base_subtotal": r2(r2(net) * rate), "base_tax": r2(tax * rate),
                            "paid_amount": D(0), "returned_total": D(0),
                            "original_invoice": "SI-2027-00001" if n == 5 else None,
                            # V-25 copies the original's unit price to a return, so the sale of event 3 is 15 × 2,000.00
                            "items": [{"line": 1, "account": "5101" if n == 2 else "4101", "quantity": D(QTY[n]),
                                       "unit_price": r2(net / QTY[n]), "discount_amount": D(0), "tax": "VAT16", "tax_rate": vat,
                                       "line_subtotal": r2(net), "tax_amount": tax, "line_total": total,
                                       "original_line": 1 if n == 5 else None}]}
        if n == 2:
            post(n, day, "purchase_invoice", number, [(5101, None, cur, rate, net, 0), (1105, None, cur, rate, tax, 0),
                                                    (2101, p, cur, rate, 0, total)])
        elif n == 5:
            post(n, day, "sales_return", number, [(4101, None, cur, rate, net, 0), (2103, None, cur, rate, tax, 0),
                                                (1102, p, cur, rate, 0, total)])
            invoices["SI-2027-00001"]["returned_total"] += total
        else:
            post(n, day, "sales_invoice", number, [(1102, p, cur, rate, total, 0), (4101, None, cur, rate, 0, net),
                                                 (2103, None, cur, rate, 0, tax)])
    vouchers = []

    cash_of = {c["account"]: c["name_ar"] for c in CASH_ACCOUNTS}

    def voucher(n, vtype, method, debit_acc, credit_acc, alloc):
        _, day, _, number, p, cur, rate, amt, _, _ = ev(n)
        lines = []
        inv = invoices.get(alloc)
        part_rate = inv["rate"] if inv else rate  # rules 4.1: an allocation at its invoice's rate
        if vtype == "receipt":
            lines = [(debit_acc, None, cur, rate, amt, 0), (credit_acc, p, cur, part_rate, 0, amt)]
        else:
            lines = [(debit_acc, p, cur, part_rate, amt, 0), (credit_acc, None, cur, rate, 0, amt)]
        diff = r2(amt * rate) - r2(amt * part_rate)
        if diff:  # rules 4.15: the gain or loss in base currency
            gain = diff if vtype == "receipt" else -diff
            lines.append((4201, None, "ILS", one, max(-gain, 0), max(gain, 0)))
        post(n, day, vtype, number, lines)
        if inv:
            inv["paid_amount"] += amt
        vouchers.append({"number": number, "type": vtype, "date": day, "partner": PARTNERS[p]["code"],
                         "payment_method": method, "cash_account": next((str(a) for a in (debit_acc, credit_acc) if a in cash_of), None),
                         "currency": cur, "rate": rate, "amount": amt,
                         "base_amount": r2(amt * rate), "allocations": [{"invoice": alloc, "amount": amt}] if alloc else [],
                         "status": "posted", "entry": entries[-1]["number"]})

    voucher(6, "receipt", "cash", 1101, 1102, None)
    voucher(7, "receipt", "cheque", 1103, 1102, "SI-2027-00001")
    post(8, ev(8)[1], "cheque", "CHQ-1 deposited", [(1104, None, "ILS", one, amount(8), 0), (1103, None, "ILS", one, 0, amount(8))])
    post(9, ev(9)[1], "cheque", "CHQ-1 collected", [(1112, None, "ILS", one, amount(9), 0), (1104, None, "ILS", one, 0, amount(9))])
    voucher(10, "receipt", "cheque", 1103, 1102, "SI-2027-00001")
    post(10, ev(10)[9], "cheque", "CHQ-2 deposited", [(1104, None, "ILS", one, amount(10), 0), (1103, None, "ILS", one, 0, amount(10))])
    # rules 4.10: the bounce releases the allocation and books it back at the invoice's rate
    post(11, ev(11)[1], "cheque", "CHQ-2 bounced", [(1102, "A", "ILS", one, amount(11), 0), (1104, None, "ILS", one, 0, amount(11))])
    invoices["SI-2027-00001"]["paid_amount"] -= amount(11)
    vouchers[-1]["allocations"][0]["released_amount"] = amount(11)
    voucher(12, "payment", "bank_transfer", 2101, 1112, "PI-2027-00001")
    voucher(13, "receipt", "bank_transfer", 1111, 1102, "SI-2027-00002")
    post(14, ev(14)[1], "manual", None, [(5202, None, "ILS", one, amount(14), 0), (1112, None, "ILS", one, 0, amount(14))])

    for inv in invoices.values():  # rules 4.15, the state table
        t, paid, ret = inv["total"], inv["paid_amount"], inv["returned_total"]
        inv["open_balance"] = D(0) if inv["type"] == "sales_return" else t - paid - ret
        inv["status"] = ("approved" if inv["type"] == "sales_return" else "cancelled" if ret >= t else
                         "paid" if paid + ret >= t else "partially_paid" if paid > 0 else "approved")
    return entries, invoices, vouchers


def reports(entries, invoices):
    lines = [dict(l, entry=e["number"], date=e["date"], type=e["type"]) for e in entries for l in e["lines"]]
    zero = D(0)

    def sums(code):
        ls = [l for l in lines if l["account"] == code]
        return sum((l["base_debit"] for l in ls), zero), sum((l["base_credit"] for l in ls), zero)

    tb_rows, tot = [], {k: zero for k in ("opening_debit", "opening_credit", "period_debit", "period_credit",
                                          "closing_debit", "closing_credit")}
    for code in sorted(ACCOUNTS):
        d, c = sums(code)
        row = {"code": str(code), "opening_debit": zero, "opening_credit": zero, "period_debit": d,
               "period_credit": c, "closing_debit": max(d - c, zero), "closing_credit": max(c - d, zero)}
        tb_rows.append(row)
        for k in tot:
            tot[k] += row[k]

    def bal(code, debit_side=True):
        d, c = sums(code)
        return d - c if debit_side else c - d

    revenue = [{"code": str(c), "amount": bal(c, False)} for c in sorted(ACCOUNTS) if ACCOUNTS[c][1] == "revenue"]
    expenses = [{"code": str(c), "amount": bal(c)} for c in sorted(ACCOUNTS) if ACCOUNTS[c][1] == "expense"]
    rev, exp = sum(r["amount"] for r in revenue), sum(r["amount"] for r in expenses)
    profit = rev - exp
    sect = lambda t, side: [{"code": str(c), "balance": bal(c, side)} for c in sorted(ACCOUNTS) if ACCOUNTS[c][1] == t]
    assets, liabilities, equity = sect("asset", True), sect("liability", False), sect("equity", False)
    ta, tl, te = (sum(r["balance"] for r in x) for x in (assets, liabilities, equity))

    sales_docs = [i for i in invoices.values() if i["type"] in ("sales", "sales_return")]
    sign = lambda i: -1 if i["type"].endswith("return") else 1
    s_taxable = sum(sign(i) * i["base_subtotal"] for i in sales_docs)
    s_tax = sum(sign(i) * i["base_tax"] for i in sales_docs)
    p_docs = [i for i in invoices.values() if i["type"] == "purchase"]
    p_taxable, p_tax = sum(i["base_subtotal"] for i in p_docs), sum(i["base_tax"] for i in p_docs)

    def statement(code, partner=None, currency_view=False, credit_side=False):
        ls = [l for l in lines if l["account"] == code and (partner is None or l["partner"] == partner)]
        run, out = zero, []
        for l in ls:
            dr, cr = (l["debit"], l["credit"]) if currency_view else (l["base_debit"], l["base_credit"])
            run += (cr - dr) if credit_side else (dr - cr)
            out.append({"entry": l["entry"], "date": l["date"].isoformat(), "debit": s4(dr), "credit": s4(cr), "balance": s4(run)})
        base = sum((l["base_credit"] - l["base_debit"]) if credit_side else (l["base_debit"] - l["base_credit"]) for l in ls)
        return {"lines": out, "opening_balance": s4(zero), "closing_balance": s4(run), "closing_base_balance": s4(base)}

    aging = []
    for key, p in PARTNERS.items():
        kind = "sales" if p["kind"] == "customer" else "purchase"
        open_inv = [i for i in invoices.values() if i["partner"] == p["code"] and i["type"] == kind and i["open_balance"] > 0]
        buckets = {k: zero for k in ("not_due", "days_1_30", "days_31_60", "days_61_90", "days_over_90")}
        for i in open_inv:  # no due date in the scenario: aged from the invoice date
            days = (AS_OF - i["date"]).days
            k = ("not_due" if days <= 0 else "days_1_30" if days <= 30 else "days_31_60" if days <= 60
                 else "days_61_90" if days <= 90 else "days_over_90")
            buckets[k] += i["open_balance"]
        balance = D(statement(p["control"], p["code"], True, p["kind"] == "supplier")["closing_balance"])
        if balance == 0 and not open_inv:
            continue  # PK-08 DebtAgingQuery: a party with a zero balance and nothing open is left out
        aging.append(dict({"partner": p["code"], "kind": p["kind"], "currency": p["currency"]},
                          **{k: s4(v) for k, v in buckets.items()},
                          unlinked=s4(balance - sum(buckets.values())), balance=s4(balance)))

    cash = sum(bal(c["account"]) for c in CASH_ACCOUNTS)
    return {
        "range": {"date_from": "2027-01-01", "date_to": AS_OF.isoformat()},
        "trial_balance": {"rows": [{k: (v if k == "code" else s4(v)) for k, v in r.items()} for r in tb_rows],
                          "totals": {k: s4(v) for k, v in tot.items()},
                          "is_balanced": tot["closing_debit"] == tot["closing_credit"],
                          "difference": s4(tot["closing_debit"] - tot["closing_credit"])},
        "income_statement": {"revenue": [{"code": r["code"], "amount": s4(r["amount"])} for r in revenue],
                             "expenses": [{"code": r["code"], "amount": s4(r["amount"])} for r in expenses],
                             "totals": {"revenue": s4(rev), "expenses": s4(exp), "net_profit": s4(profit)},
                             "monthly": [{"month": "2027-01", "net_profit": s4(profit)}]},
        "balance_sheet": {"assets": [{"code": r["code"], "balance": s4(r["balance"])} for r in assets],
                          "liabilities": [{"code": r["code"], "balance": s4(r["balance"])} for r in liabilities],
                          "equity": [{"code": r["code"], "balance": s4(r["balance"])} for r in equity],
                          "unclosed_profit": s4(profit),
                          "totals": {"assets": s4(ta), "liabilities": s4(tl), "equity": s4(te + profit),
                                     "liabilities_and_equity": s4(tl + te + profit)},
                          "is_balanced": ta == tl + te + profit, "difference": s4(ta - tl - te - profit),
                          "same_after_period_lock": True},
        "tax": {"sales": [{"tax": "VAT16", "tax_rate": s4(VAT), "documents_count": len(sales_docs),
                           "base_taxable_amount": s4(s_taxable), "base_tax_amount": s4(s_tax)}],
                "purchases": [{"tax": "VAT16", "tax_rate": s4(VAT), "documents_count": len(p_docs),
                               "base_taxable_amount": s4(p_taxable), "base_tax_amount": s4(p_tax)}],
                "sales_total": {"base_taxable_amount": s4(s_taxable), "base_tax_amount": s4(s_tax)},
                "purchases_total": {"base_taxable_amount": s4(p_taxable), "base_tax_amount": s4(p_tax)}, "output_tax": s4(s_tax), "input_tax": s4(p_tax), "net_tax": s4(s_tax - p_tax),
                "ledger_check": [{"account": "2103", "report_amount": s4(s_tax), "ledger_amount": s4(bal(2103, False)),
                                  "difference": s4(s_tax - bal(2103, False))},
                                 {"account": "1105", "report_amount": s4(p_tax), "ledger_amount": s4(bal(1105)),
                                  "difference": s4(p_tax - bal(1105))}]},
        "account_statements": {"1101": statement(1101), "1112": statement(1112),
                               "1111": dict(statement(1111, currency_view=True), view_currency="USD")},
        "partner_statements": {p["code"]: dict(statement(p["control"], p["code"], True, p["kind"] == "supplier"),
                                               currency=p["currency"], side="credit" if p["kind"] == "supplier" else "debit")
                               for p in PARTNERS.values()},
        "aging": {"as_of": AS_OF.isoformat(), "rows": aging},
        "dashboard": {"figures": {"cash_total": {"value": s4(cash)}, "receivables_total": {"value": s4(bal(1102))},
                                  "payables_total": {"value": s4(bal(2101, False))}, "net_profit": {"value": s4(profit)}},
                      "monthly": [{"month": "2027-01", "revenue": s4(rev), "expenses": s4(exp), "net_profit": s4(profit)}],
                      "cash_by_month": [{"month": "2027-01", "balance": s4(cash)}],
                      "top_expenses": [{"account": {"code": r["code"]}, "amount": s4(r["amount"])}
                                       for r in sorted(expenses, key=lambda r: -r["amount"])[:5]],
                      "top_expenses_other": s4(sum(r["amount"] for r in sorted(expenses, key=lambda r: -r["amount"])[5:]))},
    }


def build_json():
    entries, invoices, vouchers = calculate()
    rep = reports(entries, invoices)
    money = lambda d: {k: (s4(v) if isinstance(v, Decimal) and k != "rate" else f"{v:.8f}" if k == "rate"
                           else v.isoformat() if isinstance(v, date) else v) for k, v in d.items()}
    return {
        "about": "Hand-calculated scenario of brief ST-06. Written by scripts/scenario.py json; "
                 "docs/scenario.xlsx holds the same figures as formulas. Amounts are strings with four decimals "
                 "(conventions C2), rates with eight; the base currency is ILS.",
        "company": {"base_currency": "ILS", "fiscal_year": "2027", "start_date": "2027-01-01", "end_date": "2027-12-31",
                    "periods": 12, "branches": 1, "tax": {"code": "VAT16", "rate": s4(VAT), "sales_account": "2103",
                                                          "purchase_account": "1105"}},
        "chart": {"seeded": "PK-04 chart of accounts (52 accounts, with the empty group 1110 'البنوك' under 11)",
                  "added": [{"code": str(c), "name_ar": a[0], "type": "asset", "is_group": False, "parent": "1110", "currency": a[3]}
                            for c, a in ACCOUNTS.items() if a[4]],
                  "limited_to_currency": [{"code": str(c), "currency": a[3]} for c, a in ACCOUNTS.items() if a[3]],
                  "used": [{"code": str(c), "name_ar": a[0], "type": a[1], "system_key": a[2]} for c, a in ACCOUNTS.items()]},
        "partners": [dict(p, control=str(p["control"])) for p in PARTNERS.values()],
        "cash_accounts": [dict(c, account=str(c["account"])) for c in CASH_ACCOUNTS],
        "exchange_rates": [{"currency": c, "date": d.isoformat(), "rate": f"{r:.8f}"} for c, d, r in RATES],
        "events": [{"no": e[0], "date": e[1].isoformat(), "event": e[2], "document": e[3]} for e in EVENTS],
        "invoices": [dict(money(i), items=[money(t) for t in i["items"]]) for i in invoices.values()],
        "vouchers": [dict(money(v), allocations=[money(a) for a in v["allocations"]]) for v in vouchers],
        "cheques": [{"number": n, "direction": "incoming", "voucher": ev(rv)[3], "partner": PARTNERS[ev(rv)[4]]["code"],
                     "currency": ev(rv)[5], "amount": s4(amount(rv)),
                     "due_date": ev(rv)[1].isoformat(), "bank_name": "بنك القدس", "received": ev(rv)[1].isoformat(),
                     "deposited": (ev(dep)[9] if dep == rv else ev(dep)[1]).isoformat(), "deposited_in": "1112",
                     "final_date": ev(fin)[1].isoformat(), "status": st} for n, rv, dep, fin, st in CHEQUES],
        "entries": [{"number": e["number"], "date": e["date"].isoformat(), "type": e["type"], "event": e["event"],
                     "source": e["source"], "total": s4(e["total"]),
                     "lines": [dict(money(l), account=str(l["account"])) for l in e["lines"]]} for e in entries],
        "january": {"locked_on": "2027-01-31",
                    "refused": {"entry_date": ev(15)[9].isoformat(), "lines": [
                        {"account": "5202", "debit": s4(amount(15))}, {"account": "1112", "credit": s4(amount(15))}],
                        "status": 409, "code": "period_locked", "next_number": f"JV-2027-{len(entries) + 1:05d}"}},
        "reports": rep,
    }


# ---------------------------------------------------------------- the workbook, formulas only

def build_xlsx():
    from openpyxl import Workbook
    from openpyxl.styles import Font, PatternFill
    from openpyxl.workbook.defined_name import DefinedName

    wb = Workbook()
    bold, blue, title = Font(name="Arial", bold=True), Font(name="Arial", color="0000FF"), Font(name="Arial", bold=True, size=13)
    check_fill = PatternFill("solid", fgColor="FFF2CC")
    MONEY, DATE = "#,##0.00;-#,##0.00;0.00", "dd/mm/yyyy"
    names = {}

    def sheet(name, heading, note, headers, widths):
        ws = wb.create_sheet(name)
        ws["A1"], ws["A2"] = heading, note
        ws["A1"].font = title
        for i, h in enumerate(headers):
            c = ws.cell(row=4, column=i + 1, value=h)
            c.font = bold
            ws.column_dimensions[c.column_letter].width = widths[i] if i < len(widths) else 14
        return ws

    def put(ws, row, values, fmt=None):
        for i, v in enumerate(values):
            if v is None:
                continue
            c = ws.cell(row=row, column=i + 1, value=v)
            c.font = Font(name="Arial")
            if fmt and i < len(fmt) and fmt[i]:
                c.number_format = fmt[i]
        return row

    def name(key, ws, cell, check=False):
        names[key] = (ws.title, cell)
        wb.defined_names[key] = DefinedName(key, attr_text=f"'{ws.title}'!${cell[0]}${cell[1:]}")
        if check:
            ws[cell].fill = check_fill

    del wb["Sheet"]
    # Events ------------------------------------------------------------
    es = sheet("Events", "Scenario events (brief ST-06)", "Blue cells are the inputs of the brief; every other number in this workbook is a formula.",
               ["#", "Date", "Event", "Document", "Partner", "Currency", "Rate", "Amount", "VAT %", "Second date"],
               [5, 12, 70, 18, 9, 9, 8, 13, 7, 12])
    ER = lambda n, col: f"Events!${col}${n + 4}"
    for e in EVENTS:
        n, day, text, doc, p, cur, rate, amt, vat, d2 = e
        r = n + 4
        amt_cell = f"=H{int(amt[1:]) + 4}" if isinstance(amt, str) else (float(amt) if amt is not None else None)
        put(es, r, [n, day, text, doc, PARTNERS[p]["code"] if p else None, cur, float(rate), amt_cell,
                    float(vat) if vat is not None else None, d2], [None, DATE, None, None, None, None, "0.00", MONEY, "0", DATE])
        for col in "BGHIJ":
            if not str(es[f"{col}{r}"].value or "").startswith("="):
                es[f"{col}{r}"].font = blue
    put(es, 21, ["Opening balances (event 1)"])
    es["A21"].font = bold
    put(es, 22, ["Account", "Partner", "Debit", "Credit"])
    for i, (acc, p, d, c) in enumerate(OPENING):
        put(es, 23 + i, [acc, PARTNERS[p]["code"] if p else None, float(d), float(c)], [None, None, MONEY, MONEY])
        for col in "ACD":
            es[f"{col}{23 + i}"].font = blue
    put(es, 28, ["Total", None, "=SUM(C23:C27)", "=SUM(D23:D27)", "=C28-D28"], [None, None, MONEY, MONEY, MONEY])
    es["F28"] = "check: debit minus credit"
    name("chk_opening", es, "E28", True)
    put(es, 30, ["Aging as of", AS_OF], [None, DATE])
    es["B30"].font = blue
    put(es, 31, ["Base currency", "ILS"])
    put(es, 32, ["Partners", "C-001 customer A (ILS), C-002 customer B (USD), S-001 supplier X (ILS); no payment terms, so no due dates"])
    put(es, 33, ["Cash accounts", "1101 cash box ILS, 1112 bank ILS, 1111 bank USD (the two banks added under the seeded group 1110 'البنوك')"])
    put(es, 34, ["Exchange rates", "USD 3.70 on 08/01/2027, USD 3.75 on 26/01/2027"])

    # Entries -----------------------------------------------------------
    ws = sheet("Entries", "Journal lines of every event (rules section 4)",
               "Base = ROUND(amount × rate, 2). The check cell on the first line of each entry is base debit minus base credit of the whole entry.",
               ["Event", "Date", "Entry", "Type", "Account", "Account name", "Partner", "Currency", "Rate", "Debit",
                "Credit", "Base debit", "Base credit", "Check"], [6, 12, 15, 17, 8, 24, 9, 9, 8, 13, 13, 13, 13, 9])
    H = lambda n: ER(n, "H")
    G = lambda n: ER(n, "G")
    VATF = lambda n: f"ROUND({H(n)}*{ER(n, 'I')}/100,2)"
    P = lambda k: PARTNERS[k]["code"]
    spec = [  # event, date cell, type, [(account, partner, currency, rate, debit, credit)]; {0},{1} = rows of this entry
        (1, ER(1, "B"), "opening", [(f"=Events!A{23 + i}", f"=IF(Events!B{23 + i}=\"\",\"\",Events!B{23 + i})", "ILS", "1",
                                     f"=Events!C{23 + i}", f"=Events!D{23 + i}") for i in range(5)]),
        (2, ER(2, "B"), "purchase_invoice", [(5101, None, "ILS", G(2), H(2), 0), (1105, None, "ILS", G(2), VATF(2), 0),
                                             (2101, P("X"), "ILS", G(2), 0, "J{0}+J{1}")]),
        (3, ER(3, "B"), "sales_invoice", [(1102, P("A"), "ILS", G(3), "K{1}+K{2}", 0), (4101, None, "ILS", G(3), 0, H(3)),
                                          (2103, None, "ILS", G(3), 0, VATF(3))]),
        (4, ER(4, "B"), "sales_invoice", [(1102, P("B"), "USD", G(4), "K{1}+K{2}", 0), (4101, None, "USD", G(4), 0, H(4)),
                                          (2103, None, "USD", G(4), 0, VATF(4))]),
        (5, ER(5, "B"), "sales_return", [(4101, None, "ILS", G(5), H(5), 0), (2103, None, "ILS", G(5), VATF(5), 0),
                                         (1102, P("A"), "ILS", G(5), 0, "J{0}+J{1}")]),
        (6, ER(6, "B"), "receipt", [(1101, None, "ILS", G(6), H(6), 0), (1102, P("A"), "ILS", G(6), 0, H(6))]),
        (7, ER(7, "B"), "receipt", [(1103, None, "ILS", G(7), H(7), 0), (1102, P("A"), "ILS", G(3), 0, H(7))]),
        (8, ER(8, "B"), "cheque", [(1104, None, "ILS", G(7), H(8), 0), (1103, None, "ILS", G(7), 0, H(8))]),
        (9, ER(9, "B"), "cheque", [(1112, None, "ILS", G(7), H(9), 0), (1104, None, "ILS", G(7), 0, H(9))]),
        (10, ER(10, "B"), "receipt", [(1103, None, "ILS", G(10), H(10), 0), (1102, P("A"), "ILS", G(3), 0, H(10))]),
        (10, ER(10, "J"), "cheque", [(1104, None, "ILS", G(10), H(10), 0), (1103, None, "ILS", G(10), 0, H(10))]),
        (11, ER(11, "B"), "cheque", [(1102, P("A"), "ILS", G(3), H(11), 0), (1104, None, "ILS", G(10), 0, H(11))]),
        (12, ER(12, "B"), "payment", [(2101, P("X"), "ILS", G(2), H(12), 0), (1112, None, "ILS", G(12), 0, H(12))]),
        (13, ER(13, "B"), "receipt", [(1111, None, "USD", G(13), H(13), 0), (1102, P("B"), "USD", G(4), 0, H(13)),
                                      (4201, None, "ILS", "1", 0, "L{0}-M{1}")]),
        (14, ER(14, "B"), "manual", [(5202, None, "ILS", G(14), H(14), 0), (1112, None, "ILS", G(14), 0, H(14))]),
    ]
    f = lambda v, rows: v if isinstance(v, (int, float)) and not isinstance(v, bool) else (
        v if str(v).startswith("=") else "=" + str(v).format(*rows))
    TB_LAST = 4 + len(ACCOUNTS)
    E_LAST = 4 + sum(len(ls) for _, _, _, ls in spec)
    row, entry_rows, line_rows, meta = 5, [], [], {}  # meta: row → (account, partner) of the line
    for k, (n, dcell, etype, ls) in enumerate(spec):
        number = f"JV-2027-{k + 1:05d}"
        rows = list(range(row, row + len(ls)))
        entry_rows.append(rows)
        for j, (acc, partner, cur, rate, dr, cr) in enumerate(ls):
            r = rows[j]
            put(ws, r, [n, "=" + dcell, number, etype, acc if isinstance(acc, int) else acc,
                        f"=INDEX('Trial balance'!$B$5:$B${TB_LAST},MATCH(E{r},'Trial balance'!$A$5:$A${TB_LAST},0))",
                        partner, cur, f(rate, rows) if not str(rate).isdigit() else int(rate), f(dr, rows), f(cr, rows),
                        f"=ROUND(J{r}*I{r},2)", f"=ROUND(K{r}*I{r},2)",
                        f"=ROUND(SUMIFS($L$5:$L${E_LAST},$C$5:$C${E_LAST},C{r})-SUMIFS($M$5:$M${E_LAST},$C$5:$C${E_LAST},C{r}),2)" if j == 0 else None],
                [None, DATE, None, None, None, None, None, None, "0.00", MONEY, MONEY, MONEY, MONEY, MONEY])
            if j == 0:
                name(f"chk_entry_{k + 1}", ws, f"N{r}", True)
            line_rows.append(r)
            meta[r] = (OPENING[j][0], P(OPENING[j][1]) if OPENING[j][1] else None) if n == 1 else (acc, partner)
        row += len(ls)
    last = row - 1
    put(ws, row + 1, [None, None, "Total", None, None, None, None, None, None, None, None,
                      f"=SUM(L5:L{last})", f"=SUM(M5:M{last})", f"=L{row + 1}-M{row + 1}"],
        [None] * 11 + [MONEY, MONEY, MONEY])
    name("entries_total_debit", ws, f"L{row + 1}")
    name("chk_entries", ws, f"N{row + 1}", True)
    ws.freeze_panes = "A5"
    rng = lambda col: f"Entries!${col}$5:${col}${last}"
    line_at = lambda k, j: entry_rows[k - 1][j]  # entry number k (1-based), line j

    # Trial balance -----------------------------------------------------
    tb = sheet("Trial balance", "Trial balance, 01/01/2027 to 31/01/2027 (base currency ILS)",
               "Final accounts used by the scenario; the opening columns of the report are zero, because the year starts on 01/01/2027.",
               ["Code", "Name", "Type", "System key", "Debit", "Credit", "Balance debit", "Balance credit"],
               [8, 26, 10, 24, 14, 14, 14, 14])
    TB = {}
    for i, code in enumerate(sorted(ACCOUNTS)):
        r = 5 + i
        a = ACCOUNTS[code]
        TB[code] = r
        put(tb, r, [code, a[0], a[1], a[2], f"=SUMIFS({rng('L')},{rng('E')},A{r})", f"=SUMIFS({rng('M')},{rng('E')},A{r})",
                    f"=MAX(E{r}-F{r},0)", f"=MAX(F{r}-E{r},0)"], [None, None, None, None, MONEY, MONEY, MONEY, MONEY])
        for col, key in (("E", "period_debit"), ("F", "period_credit"), ("G", "closing_debit"), ("H", "closing_credit")):
            name(f"tb_{code}_{key}", tb, f"{col}{r}")
    tr = 5 + len(ACCOUNTS)
    put(tb, tr, ["Total", None, None, None, f"=SUM(E5:E{tr - 1})", f"=SUM(F5:F{tr - 1})", f"=SUM(G5:G{tr - 1})", f"=SUM(H5:H{tr - 1})"],
        [None, None, None, None, MONEY, MONEY, MONEY, MONEY])
    put(tb, tr + 1, ["Difference", None, None, None, f"=E{tr}-F{tr}", None, f"=G{tr}-H{tr}"], [None, None, None, None, MONEY, None, MONEY])
    for col, key in (("E", "period_debit"), ("F", "period_credit"), ("G", "closing_debit"), ("H", "closing_credit")):
        name(f"tb_total_{key}", tb, f"{col}{tr}")
    name("chk_tb_period", tb, f"E{tr + 1}", True)
    name("chk_tb_closing", tb, f"G{tr + 1}", True)
    TBQ = "'Trial balance'"
    col = lambda c: f"{TBQ}!${c}$5:${c}${TB_LAST}"
    side = lambda code, debit: (f"(SUMIFS({col('E')},{col('A')},{code})-SUMIFS({col('F')},{col('A')},{code}))" if debit else
                                f"(SUMIFS({col('F')},{col('A')},{code})-SUMIFS({col('E')},{col('A')},{code}))")

    # Income statement --------------------------------------------------
    inc = sheet("Income statement", "Income statement, January 2027", "Revenue = credit − debit; expenses = debit − credit; read from the trial balance.",
                ["Code", "Account", "Amount"], [8, 28, 14])
    r = 5
    put(inc, r, ["Revenue"]); inc[f"A{r}"].font = bold
    first = r + 1
    for code in sorted(c for c in ACCOUNTS if ACCOUNTS[c][1] == "revenue"):
        r += 1
        put(inc, r, [code, ACCOUNTS[code][0], "=" + side(code, False)], [None, None, MONEY])
        name(f"is_{code}", inc, f"C{r}")
    r += 1
    put(inc, r, ["Total revenue", None, f"=SUM(C{first}:C{r - 1})"], [None, None, MONEY]); rev_row = r
    name("is_revenue", inc, f"C{r}")
    r += 2
    put(inc, r, ["Expenses"]); inc[f"A{r}"].font = bold
    first = r + 1
    for code in sorted(c for c in ACCOUNTS if ACCOUNTS[c][1] == "expense"):
        r += 1
        put(inc, r, [code, ACCOUNTS[code][0], "=" + side(code, True)], [None, None, MONEY])
        name(f"is_{code}", inc, f"C{r}")
    r += 1
    put(inc, r, ["Total expenses", None, f"=SUM(C{first}:C{r - 1})"], [None, None, MONEY]); exp_row = r
    name("is_expenses", inc, f"C{r}")
    r += 2
    put(inc, r, ["Net profit", None, f"=C{rev_row}-C{exp_row}"], [None, None, MONEY]); inc[f"A{r}"].font = bold
    name("is_net_profit", inc, f"C{r}")
    profit_ref = f"'Income statement'!$C${r}"

    # Balance sheet -----------------------------------------------------
    bs = sheet("Balance sheet", "Balance sheet at 31/01/2027", "Assets = liabilities + equity + the profit of the year not closed. The same before and after January is locked.",
               ["Code", "Account", "Balance"], [8, 28, 14])
    r, totals = 4, {}
    for label, typ, debit in (("Assets", "asset", True), ("Liabilities", "liability", False), ("Equity", "equity", False)):
        r += 1
        put(bs, r, [label]); bs[f"A{r}"].font = bold
        first = r + 1
        for code in sorted(c for c in ACCOUNTS if ACCOUNTS[c][1] == typ):
            r += 1
            put(bs, r, [code, ACCOUNTS[code][0], "=" + side(code, debit)], [None, None, MONEY])
            name(f"bs_{code}", bs, f"C{r}")
        if typ == "equity":
            r += 1
            put(bs, r, [None, "Profit of the year not closed", "=" + profit_ref], [None, None, MONEY])
            name("bs_unclosed_profit", bs, f"C{r}")
        r += 1
        put(bs, r, [f"Total {label.lower()}", None, f"=SUM(C{first}:C{r - 1})"], [None, None, MONEY])
        totals[typ] = r
        name(f"bs_total_{label.lower()}", bs, f"C{r}")
    r += 2
    put(bs, r, ["Liabilities and equity", None, f"=C{totals['liability']}+C{totals['equity']}"], [None, None, MONEY])
    name("bs_total_liabilities_and_equity", bs, f"C{r}")
    put(bs, r + 1, ["Difference", None, f"=C{totals['asset']}-C{r}"], [None, None, MONEY])
    name("chk_bs", bs, f"C{r + 1}", True)

    # Tax report --------------------------------------------------------
    tx = sheet("Tax report", "Tax report, January 2027 (VAT16, base currency)", "Each document's base amounts read from its entry; a return counts negative.",
               ["Section", "Document", "Base taxable", "Base tax"], [12, 18, 14, 14])
    E = lambda col, k, j: f"Entries!${col}${line_at(k, j)}"
    sales = [("SI-2027-00001", E("M", 3, 1), E("M", 3, 2)), ("SI-2027-00002", E("M", 4, 1), E("M", 4, 2)),
             ("SR-2027-00001", "-" + E("L", 5, 0), "-" + E("L", 5, 1))]
    r = 5
    for doc, base, tax in sales:
        put(tx, r, ["Sales", doc, "=" + base, "=" + tax], [None, None, MONEY, MONEY]); r += 1
    put(tx, r, ["Sales total", None, f"=SUM(C5:C{r - 1})", f"=SUM(D5:D{r - 1})"], [None, None, MONEY, MONEY]); srow = r
    name("tax_sales_taxable", tx, f"C{r}"); name("tax_output", tx, f"D{r}")
    r += 2
    put(tx, r, ["Purchases", "PI-2027-00001", "=" + E("L", 2, 0), "=" + E("L", 2, 1)], [None, None, MONEY, MONEY]); r += 1
    put(tx, r, ["Purchases total", None, f"=C{r - 1}", f"=D{r - 1}"], [None, None, MONEY, MONEY]); prow = r
    name("tax_purchases_taxable", tx, f"C{r}"); name("tax_input", tx, f"D{r}")
    r += 2
    put(tx, r, ["Net tax due", None, None, f"=D{srow}-D{prow}"], [None, None, None, MONEY])
    name("tax_net", tx, f"D{r}")
    r += 2
    put(tx, r, ["Ledger check", "Account", "Ledger", "Difference"]); tx[f"A{r}"].font = bold
    put(tx, r + 1, ["vat_output", 2103, "=" + side(2103, False), f"=D{srow}-C{r + 1}"], [None, None, MONEY, MONEY])
    put(tx, r + 2, ["vat_input", 1105, "=" + side(1105, True), f"=D{prow}-C{r + 2}"], [None, None, MONEY, MONEY])
    name("chk_tax_output", tx, f"D{r + 1}", True)
    name("chk_tax_input", tx, f"D{r + 2}", True)

    # Statements --------------------------------------------------------
    st = sheet("Statements", "Statements of account of A, B and X", "Lines of each party on its control account, in the party's currency; balance runs debit − credit (credit − debit for X).",
               ["Party", "Date", "Entry", "Debit", "Credit", "Balance", "Base debit", "Base credit"], [10, 12, 15, 13, 13, 13, 13, 13])
    r = 5
    for key in ("A", "B", "X"):
        p = PARTNERS[key]
        credit_side = p["kind"] == "supplier"
        put(st, r, [f"{p['code']} {p['name_ar']} ({p['currency']}, account {p['control']})"]); st[f"A{r}"].font = bold
        r += 1
        first = r
        for er in line_rows:
            if meta[er] == (p["control"], p["code"]):
                prev = f"F{r - 1}" if r > first else "0"
                move = f"E{r}-D{r}" if credit_side else f"D{r}-E{r}"
                put(st, r, [p["code"], f"=Entries!B{er}", f"=Entries!C{er}", f"=Entries!J{er}", f"=Entries!K{er}",
                            f"={prev}+{move}", f"=Entries!L{er}", f"=Entries!M{er}"],
                    [None, DATE, None, MONEY, MONEY, MONEY, MONEY, MONEY])
                r += 1
        base = f"SUM(H{first}:H{r - 1})-SUM(G{first}:G{r - 1})" if credit_side else f"SUM(G{first}:G{r - 1})-SUM(H{first}:H{r - 1})"
        put(st, r, ["Closing", None, None, None, None, f"=F{r - 1}", f"={base}"], [None, None, None, None, None, MONEY, MONEY])
        st[f"H{r}"] = "← closing base balance"
        name(f"st_{p['code'].replace('-', '')}_closing", st, f"F{r}")
        name(f"st_{p['code'].replace('-', '')}_base", st, f"G{r}")
        r += 2

    # Cheques -----------------------------------------------------------
    cq = sheet("Cheques", "Incoming cheques and their state", "Invariants 4 and 5: the cheque accounts equal the cheques in hand and deposited.",
               ["Cheque", "Partner", "Amount", "Received", "Deposited", "Final event", "State"], [10, 9, 13, 12, 12, 12, 12])
    put(cq, 5, ["CHQ-1", "C-001", f"=Entries!J{line_at(7, 0)}", f"=Entries!B{line_at(7, 0)}", f"=Entries!B{line_at(8, 0)}",
                f"=Entries!B{line_at(9, 0)}", "collected"], [None, None, MONEY, DATE, DATE, DATE])
    put(cq, 6, ["CHQ-2", "C-001", f"=Entries!J{line_at(10, 0)}", f"=Entries!B{line_at(10, 0)}", f"=Entries!B{line_at(11, 0)}",
                f"=Entries!B{line_at(12, 0)}", "bounced"], [None, None, MONEY, DATE, DATE, DATE])
    put(cq, 8, ["Check", "Account", "Ledger", "Cheques", "Difference"]); cq["A8"].font = bold
    put(cq, 9, ["in_hand", 1103, "=" + side(1103, True), '=SUMIFS(C5:C6,G5:G6,"in_hand")', "=C9-D9"], [None, None, MONEY, MONEY, MONEY])
    put(cq, 10, ["deposited", 1104, "=" + side(1104, True), '=SUMIFS(C5:C6,G5:G6,"deposited")', "=C10-D10"], [None, None, MONEY, MONEY, MONEY])
    name("chk_notes_receivable", cq, "E9", True)
    name("chk_under_collection", cq, "E10", True)

    # Aging -------------------------------------------------------------
    ag = sheet("Aging", "Debt aging as of 31/01/2027", "No invoice has a due date, so each is aged from its invoice date (PK-08 DebtAgingQuery). Returns are never in a bucket.",
               ["Party", "Invoice", "Date", "Total", "Paid", "Returned", "Open", "Days", "Not due", "1-30", "31-60", "61-90", "Over 90"],
               [9, 16, 12, 13, 13, 13, 13, 7, 12, 12, 12, 12, 12])
    inv_rows = [
        ("C-001", "SI-2027-00001", 3, f"Entries!J{line_at(3, 0)}",
         f"Entries!K{line_at(7, 1)}+Entries!K{line_at(10, 1)}-Entries!J{line_at(12, 0)}", f"Entries!K{line_at(5, 2)}"),
        ("C-002", "SI-2027-00002", 4, f"Entries!J{line_at(4, 0)}", f"Entries!K{line_at(14, 1)}", "0"),
        ("S-001", "PI-2027-00001", 2, f"Entries!K{line_at(2, 2)}", f"Entries!J{line_at(13, 0)}", "0"),
    ]
    r = 5
    for party, doc, n, tot, paid, ret in inv_rows:
        put(ag, r, [party, doc, "=" + ER(n, "B"), "=" + tot, "=" + paid, "=" + ret, f"=D{r}-E{r}-F{r}", f"=Events!$B$30-C{r}",
                    f"=IF(H{r}<=0,G{r},0)", f"=IF(AND(H{r}>=1,H{r}<=30),G{r},0)", f"=IF(AND(H{r}>30,H{r}<=60),G{r},0)",
                    f"=IF(AND(H{r}>60,H{r}<=90),G{r},0)", f"=IF(H{r}>90,G{r},0)"],
            [None, None, DATE, MONEY, MONEY, MONEY, MONEY, "0", MONEY, MONEY, MONEY, MONEY, MONEY])
        r += 1
    r += 1
    put(ag, r, ["Party", "Balance", "Not due", "1-30", "31-60", "61-90", "Over 90", "Unlinked"])
    for c in range(1, 9):
        ag.cell(row=r, column=c).font = bold
    for party in ("C-001", "C-002", "S-001"):
        r += 1
        bal = f"Statements!{names['st_' + party.replace('-', '') + '_closing'][1]}"
        last_inv = 4 + len(inv_rows)
        sums = [f'=SUMIFS({c}$5:{c}${last_inv},$A$5:$A${last_inv},"{party}")' for c in "IJKLM"]
        put(ag, r, [party, "=" + bal] + sums + [f"=B{r}-SUM(C{r}:G{r})"], [None] + [MONEY] * 7)
        key = party.replace("-", "")
        for col, k in zip("BCDEFGH", ("balance", "not_due", "days_1_30", "days_31_60", "days_61_90", "days_over_90", "unlinked")):
            name(f"ag_{key}_{k}", ag, f"{col}{r}")

    # Ledger ------------------------------------------------------------
    lg = sheet("Ledger", "General ledger, January 2027 (base currency)", "Every line per account, read from Entries; the balance runs debit − credit.",
               ["Account", "Date", "Entry", "Partner", "Currency", "Base debit", "Base credit", "Balance"], [9, 12, 15, 9, 9, 13, 13, 13])
    r = 5
    for code in sorted(ACCOUNTS):
        put(lg, r, [f"{code} {ACCOUNTS[code][0]}"]); lg[f"A{r}"].font = bold
        r += 1
        first = r
        for er in line_rows:
            if meta[er][0] == code:
                prev = f"H{r - 1}" if r > first else "0"
                put(lg, r, [f"=Entries!E{er}", f"=Entries!B{er}", f"=Entries!C{er}", f'=IF(Entries!G{er}="","",Entries!G{er})',
                            f"=Entries!H{er}", f"=Entries!L{er}", f"=Entries!M{er}", f"={prev}+F{r}-G{r}"],
                    [None, DATE, None, None, None, MONEY, MONEY, MONEY])
                r += 1
        put(lg, r, ["Closing", None, None, None, None, f"=SUM(F{first}:F{r - 1})", f"=SUM(G{first}:G{r - 1})", f"=H{r - 1}"],
            [None] * 5 + [MONEY] * 3)
        name(f"lg_{code}_closing", lg, f"H{r}")
        r += 2

    order = ["Events", "Entries", "Ledger", "Trial balance", "Income statement", "Balance sheet", "Tax report", "Statements", "Cheques", "Aging"]
    wb._sheets = [wb[n] for n in order]
    for w in wb.worksheets:  # a few plain text cells were written without put()
        for c in (c for row_ in w.iter_rows() for c in row_ if c.value is not None and c.font.name != "Arial"):
            c.font = Font(name="Arial", bold=c.font.bold)
    wb.save(XLSX_PATH)
    print(f"wrote {XLSX_PATH.relative_to(DOCS.parent)} with {len(names)} named figures; recalculate it with LibreOffice")


# ---------------------------------------------------------------- the comparison

def figures(data):
    """Workbook name → expected value from scenario.json."""
    rep, out = data["reports"], {}
    for row in rep["trial_balance"]["rows"]:
        for k in ("period_debit", "period_credit", "closing_debit", "closing_credit"):
            out[f"tb_{row['code']}_{k}"] = row[k]
    for k in ("period_debit", "period_credit", "closing_debit", "closing_credit"):
        out[f"tb_total_{k}"] = rep["trial_balance"]["totals"][k]
    inc = rep["income_statement"]
    for r in inc["revenue"] + inc["expenses"]:
        out[f"is_{r['code']}"] = r["amount"]
    out.update(is_revenue=inc["totals"]["revenue"], is_expenses=inc["totals"]["expenses"], is_net_profit=inc["totals"]["net_profit"])
    bs = rep["balance_sheet"]
    for r in bs["assets"] + bs["liabilities"] + bs["equity"]:
        out[f"bs_{r['code']}"] = r["balance"]
    out.update(bs_unclosed_profit=bs["unclosed_profit"], bs_total_assets=bs["totals"]["assets"],
               bs_total_liabilities=bs["totals"]["liabilities"], bs_total_equity=bs["totals"]["equity"],
               bs_total_liabilities_and_equity=bs["totals"]["liabilities_and_equity"])
    tax = rep["tax"]
    out.update(tax_sales_taxable=tax["sales"][0]["base_taxable_amount"], tax_output=tax["output_tax"],
               tax_purchases_taxable=tax["purchases"][0]["base_taxable_amount"], tax_input=tax["input_tax"], tax_net=tax["net_tax"])
    for code, s in rep["partner_statements"].items():
        out[f"st_{code.replace('-', '')}_closing"] = s["closing_balance"]
        out[f"st_{code.replace('-', '')}_base"] = s["closing_base_balance"]
    for row in rep["aging"]["rows"]:
        key = row["partner"].replace("-", "")
        for k in ("balance", "not_due", "days_1_30", "days_31_60", "days_61_90", "days_over_90", "unlinked"):
            out[f"ag_{key}_{k}"] = row[k]
    for code, s in rep["account_statements"].items():
        if code != "1111":
            out[f"lg_{code}_closing"] = s["closing_balance"]
    out["entries_total_debit"] = s4(sum(D(e["total"]) for e in data["entries"]))
    return out


def check():
    from openpyxl import load_workbook

    errors = []
    data = build_json()
    committed = json.loads(JSON_PATH.read_text(encoding="utf-8"))
    if json.loads(json.dumps(data, ensure_ascii=False)) != committed:
        errors.append("docs/scenario.json differs from the calculation: run `python3 scripts/scenario.py json`")
    wb = load_workbook(XLSX_PATH, data_only=True)
    wf = load_workbook(XLSX_PATH)  # the formulas, to prove no figure is typed
    q4 = lambda v: None if v is None or isinstance(v, str) else D(repr(v)).quantize(D("0.0001"), rounding=ROUND_HALF_UP)

    def value(name):
        dn = wb.defined_names[name]
        (sheet, ref), = dn.destinations
        return wb[sheet][ref.replace("$", "")].value

    def formula(name):
        (sheet, ref), = wf.defined_names[name].destinations
        return str(wf[sheet][ref.replace("$", "")].value or "")

    for name in wb.defined_names:
        v = value(name)
        if name.startswith("chk_") and q4(v) != 0:
            errors.append(f"scenario.xlsx: check cell {name} is {v}, expected 0")
        if not formula(name).startswith("="):
            errors.append(f"scenario.xlsx: {name} is a typed value, not a formula")
    for name, want in figures(committed).items():
        if name not in wb.defined_names:
            errors.append(f"scenario.xlsx: no named figure {name}")
            continue
        got = value(name)
        if q4(got) != D(want):
            errors.append(f"scenario.xlsx: {name} is {got}, scenario.json says {want}")
    ws = wb["Entries"]
    xl = [r for r in ws.iter_rows(min_row=5, values_only=True) if r[0] is not None]
    js = [(e["number"], l) for e in committed["entries"] for l in e["lines"]]
    if len(xl) != len(js):
        errors.append(f"scenario.xlsx: Entries has {len(xl)} lines, scenario.json {len(js)}")
    for i, (row, (number, l)) in enumerate(zip(xl, js)):
        got = (row[2], str(row[4]), row[6] or None, row[7], q4(row[8]), q4(row[9]), q4(row[10]), q4(row[11]), q4(row[12]))
        want = (number, l["account"], l["partner"], l["currency"], D(l["rate"]).quantize(D("0.0001")),
                *(D(l[k]) for k in ("debit", "credit", "base_debit", "base_credit")))
        if got != want:
            errors.append(f"scenario.xlsx: Entries line {got} differs from scenario.json {want}")
        typed = [c for c in wf["Entries"].iter_rows(min_row=5 + i, max_row=5 + i, min_col=10, max_col=13, values_only=True)][0]
        if any(not (str(c).startswith("=") or c == 0) for c in typed):
            errors.append(f"scenario.xlsx: Entries row {5 + i} has a typed amount: {typed}")
    for w in wb.worksheets:
        for row in w.iter_rows(values_only=True):
            for v in row:
                if isinstance(v, str) and v.startswith("#") and v.endswith(("!", "?", "A")):
                    errors.append(f"scenario.xlsx: error value {v} in sheet {w.title}")
    if errors:
        print("\n".join(f"FAIL  {e}" for e in errors))
        sys.exit(1)
    print(f"OK  scenario: scenario.json equals the calculation, and {len(figures(committed))} named figures, "
          f"{len(js)} journal lines and every check cell of scenario.xlsx agree with it")


if __name__ == "__main__":
    cmd = sys.argv[1] if len(sys.argv) > 1 else "check"
    if cmd == "json":
        JSON_PATH.write_text(json.dumps(build_json(), ensure_ascii=False, indent=1) + "\n", encoding="utf-8")
        print(f"wrote {JSON_PATH.relative_to(DOCS.parent)}")
    elif cmd == "xlsx":
        build_xlsx()
    elif cmd == "check":
        check()
    else:
        sys.exit(__doc__)

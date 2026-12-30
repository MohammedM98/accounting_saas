# Rules

Version 1.0 · step `ST-02` · the reference for what the program allows.

This file holds every rule the program enforces: the twelve fixed rules (R), the 34 validation rules (V), the twelve items of the security baseline (SB), the automatic entries, the accounting invariants and the error codes. Each rule says where it is enforced, the error it returns, the test that tries to break it, and the first package that builds it. Names of tables, columns and states come from [the database](database.md); how code is written comes from [the conventions](conventions.md). After this file, no session decides an accounting rule by itself.

## Contents

1. Fixed rules (R-01 … R-12)
2. Validation rules (V-01 … V-34)
3. Security baseline (SB-01 … SB-12)
4. Automatic entries
5. Accounting invariants
6. Error codes
7. Points for the accountant and the owner

### Words used in this file

| Word | Meaning |
| --- | --- |
| Booked entry | A `journal_entries` row with `status` `posted` or `reversed`. A reversed entry stays in the books; its reversing entry cancels it |
| Base amount | `base_debit` or `base_credit` of a line: the amount in the company's base currency (conventions C2) |
| Control account | The account a partner's customer or supplier lines go to: `partners.receivable_account_id` or `partners.payable_account_id`. By default the system accounts `receivables` and `payables` |
| Cheque accounts | The three system accounts `notes_receivable`, `cheques_under_collection` and `notes_payable` |
| Open balance of an invoice | `total − paid_amount − returned_total`, in the invoice's currency |
| Live allocation | The part `amount − released_amount` of a `voucher_allocations` row whose voucher is not a draft |

How an error reaches the screen (conventions C4): a `409`, `422` or `423` response always carries one `code` from section 6. A `422` also carries `errors` by field; when several fields fail, `code` is the first rule that failed, and plain field validation (required, format, length) carries `validation_failed`.

Test names start with the rule code, for example `it('V-01 refuses a second account with the same code')`, so `docs/tests.md` and the test output can be matched to this file.

---

## 1. Fixed rules

These never bend. Each has a file in `backend/tests/Rules/` (conventions C3) whose tests attack the rule from every door: the API, the service, and the model.

### R-01 Entries balance

Statement: A booked entry has at least two lines, and the sum of its base debits equals the sum of its base credits and is above zero.
Enforced in: database constraint (`journal_entries` check `status = 'draft' OR (total_debit = total_credit AND total_debit > 0)`); PostingService (counts the lines; when at least one line is not in the base currency and the base sides differ by no more than the limit of conventions C2 (`0.05`; for an invoice or a return the larger of `0.05` and half of the base currency's smallest unit a line, decision 167), adds the `rounding` line; then compares the sums and refuses any difference; it writes `total_debit` and `total_credit` itself). An entry whose lines are all in the base currency gets no rounding line: any difference is refused.
Error: 422 `entry_unbalanced`, or 422 `entry_too_few_lines`, with the field lines. Balanced sums that both round to `0.00` in the base currency answer 422 `validation_failed` on lines (PK-05-FX-03).
Test: `backend/tests/Rules/R01Test.php`: posts an entry with debit 100 and credit 99.99 through the API and through `PostingService::post()`; posts a one-line entry; posts a USD entry whose base sides differ by `0.06` (refused) and by `0.01` (accepted with a `rounding` line); posts an invoice's entry of 20 lines at its limit of `0.10` (accepted) and at `0.11` (refused), and the same lines as a manual entry (refused); updates `total_debit` of a posted entry by raw SQL and expects the database check to refuse it (from PK-12 on the `mysql_deploy` connection, so the check is proven behind the journal guard).
Package: PK-05

### R-02 A posted entry is never edited or deleted

Statement: Once an entry is posted, its head and lines never change and it is never deleted; the only way to undo it is a new reversing entry, and the only change to the original is its `status` becoming `reversed` and its `reversed_by_id` being set.
Enforced in: PostingService (the only writer; it allows the two changes above and nothing else); model event (an `updating` or `deleting` listener on the journal entry and journal line models throws when the entry is not a draft); Policy (`update` and `delete` allow drafts only); database constraint (foreign keys restrict deleting an entry that a document, a cheque event, a fiscal year or another entry points at).
Error: 409 `entry_not_draft`.
Test: `backend/tests/Rules/R02Test.php`: sends `PUT` and `DELETE` to a posted entry; changes a line's `debit` through the model and through `save()` on the entry; calls `delete()` on a posted line; every try fails and the row is unchanged afterwards. Then reverses the entry and checks the original's lines are byte-for-byte the same. From PK-12, raw SQL as the application user against the journal guard: a line of a posted entry changed, added or removed, the entry deleted or its date changed, all refused; a draft's lines free; a reversal passes, and a reversal that also changes another column is refused.
Package: PK-05

### R-03 A locked period accepts nothing

Statement: No entry is posted, no reversal is dated, and no document is created, edited, approved or posted with a date inside a locked period. The one exception is the closing entry of a fiscal year, which the year-close service posts into the year's last period in the same transaction that closes the year (V-07).
Enforced in: PostingService (looks up the period of `entry_date` with `SELECT … FOR UPDATE` and refuses a locked one; only `type = 'closing'` from the year-close service passes); Form Request of every document (the date is checked when a draft is saved); the period-lock service (locks under the same row lock, so a post and a lock cannot cross).
Error: 409 `period_locked`, with the date field in errors.
Test: `backend/tests/Rules/R03Test.php`: locks March, then tries to post a manual entry dated 15 March, to reverse a February entry with a reversal dated 10 March, to save, approve and post an invoice, a voucher and a cheque event dated in March; runs a post and a lock at the same time in two connections and checks that either the post lands before the lock or it is refused.
Package: PK-05 (the lock itself is built in PK-04; PK-07 and PK-08 add their documents to the test)

### R-04 A document and its entry are one transaction

Statement: When an invoice is approved, a voucher is posted, a cheque changes state, a year is closed or opening balances are imported, the document's change, its number, its entry and every balance it touches (`paid_amount`, `returned_total`, `released_amount`, statuses) are written in one database transaction; if the entry is refused, nothing changes.
Enforced in: the document's service (one `DB::transaction()` around the whole action, conventions C3); PostingService (runs inside the caller's transaction and throws, never returns a half result).
Error: The code of the posting rule that refused the entry (for example R-01, R-03, R-05 or V-12), with its status; the document stays as it was.
Test: `backend/tests/Rules/R04Test.php`: approves an invoice whose line account was switched off after the draft was saved; checks the response is the posting error, the invoice is still `draft`, has no `number`, no `journal_entry_id`, the sequence's `next_number` has not moved, and no `journal_entries` row was added. Same for a voucher, a cheque deposit and a year close, with a fault injected inside PostingService after the head is written.
Package: PK-07 (PK-08 adds vouchers and cheques, PK-05 the year close, PK-11 the import)

### R-05 Posting only to final, active accounts

Statement: A booked line is always on an account that is a final account (`is_group = 0`), active, and of the entry's company; never on a group account. One exception: a reversing entry copies the original's lines, so an account switched off after the original was posted stays on its reversal (V-03 keeps the account final; `PK-05-P1-01`, for the accountant in week 7).
Enforced in: PostingService (checks every line's account when posting, except a reversal's copied lines); database constraint (the composite foreign key `(tenant_id, account_id)` refuses another company's account).
Error: 422 `account_not_postable` (a group account), `account_inactive` (a switched-off account, V-04), with the field lines.n.account_id.
Test: `backend/tests/Rules/R05Test.php`: posts a line on a group account, on a switched-off account, and on an account id of another company (the API answers 422 from the company-scoped `exists` rule, and a raw insert is refused by the composite foreign key; no line is ever posted); approves an invoice whose line account became a group after the draft was saved.
Package: PK-05

### R-06 A line keeps its currency, rate and base amount

Statement: Every line stores its own currency, its exchange rate, its amount in that currency and its base amount, and none of them is recalculated after posting, even when the rate table changes.
Enforced in: PostingService (calculates `base_debit` and `base_credit` once, at posting, with the `Money` helper of conventions C2); model event and Policy of R-02 (a posted line cannot be changed); the exchange-rate service (never touches existing lines).
Error: 409 `entry_not_draft` (any try to change a posted line, as in R-02).
Test: `backend/tests/Rules/R06Test.php`: posts a USD line at 3.70, then edits the USD rate of that date to 3.80 and adds a later rate; checks the line still holds 3.70 and its base amount, and that the trial balance has not moved.
Package: PK-05

### R-07 Numbers run with no gap and no repeat

Statement: Within a company, a document type and a fiscal year, the numbers given run 1, 2, 3 … with no gap and no repeat, and a number is given only when a document is posted or approved.
Enforced in: the `Sequence` helper (reads the `document_sequences` row with `SELECT … FOR UPDATE` inside the posting transaction, conventions and database `document_sequences`); database constraint (unique `(tenant_id, number)` on `journal_entries`, `(tenant_id, type, number)` on `invoices` and `vouchers`); R-04 (a failed transaction rolls the number back).
Error: 409 `number_taken` (only if the unique key is ever hit; the helper makes it unreachable).
Test: `backend/tests/Rules/R07Test.php`: approves 20 invoices from 4 parallel connections and checks numbers 1 to 20 with no gap; makes the 5th approval fail inside the transaction and checks the next approval takes number 5; checks a new fiscal year starts again at 1; checks a draft has `number` NULL.
Package: PK-03 (the helper and its table; PK-05, PK-07 and PK-08 use it)

### R-08 Companies are isolated

Statement: No query, route, queued job, export or report ever returns, changes or counts a row of another company.
Enforced in: middleware (sets `TenantContext` from the signed-in user, conventions C3); the `BelongsToTenant` global scope on every company-owned model; route model binding resolved inside the scope; Form Request (`exists` and `unique` rules include the company); database constraint (composite foreign keys `(tenant_id, x_id)`, database section 1); queued jobs (carry the company id and set `TenantContext` before running).
Error: 404 `not_found` (never 403, so another company's row is not revealed).
Test: `backend/tests/Rules/R08Test.php`: two companies with the same data; for every route in `route:list` under `/api/v1` (except the public list of SB-01), company B's user calls it with company A's ids and expects 404 or an empty list; runs the export, every report and a queued job as company B and checks no company A id appears in the output. Architecture test `backend/tests/Arch/TenancyTest.php`: every model in `app/Modules/*/Models` except `Tenant` and `Plan` uses `BelongsToTenant`; a static scan fails the build on `withoutGlobalScope`, `withoutGlobalScopes` or `DB::table(` outside an allow-list file reviewed in PK-01.
Package: PK-01

### R-09 Amounts are decimal everywhere

Statement: Every amount is `decimal(18,4)` in MySQL, a numeric string calculated with `bcmath` in PHP, and a string with four decimals in JSON; no amount is ever a float.
Enforced in: database (column types of database section 1; the docs check refuses `float` and `double`); the `Money` helper (the only place that calculates); casts (amount attributes use a decimal-string cast); API Resource (formats amounts as `"1234.5000"`); Form Request (amounts must match `^-?\d{1,14}(\.\d{1,4})?$`).
Error: 422 `invalid_amount` (an amount sent with more than four decimals, in exponent form, or out of range; a journal line's amount with more decimal places than its currency, decision 95).
Test: `backend/tests/Rules/R09Test.php`: sends `"0.1"` three times on a line and checks the total is exactly `"0.3000"`; sends `1e3` and `"10.12345"` and expects 422; reads every money field of every resource and checks it is a string with four decimals. Architecture test `backend/tests/Arch/MoneyTest.php`: a static scan fails the build on `float` type hints, `(float)`, `floatval(`, `round(`, `number_format(` and the `+ - * /` operators on variables named like amounts in `app/Modules`, and on `->float(` or `->double(` in `database/migrations`; the frontend lint forbids `parseFloat` and `Number(` on amount fields.
Package: PK-00 (the helper and the scan; every package keeps it green)

### R-10 One gateway to the journal

Statement: Only `PostingService` creates, changes or deletes rows of `journal_entries` and `journal_lines`; every other piece of code asks it.
Enforced in: PostingService (the only class with write methods for entries); model (the journal entry and journal line models refuse `create`, `update` and `delete` unless a flag set only by PostingService is on; each service method sets it and clears it in `try/finally`, so a failed post never leaves it on in a long-running queue worker).
Error: None at run time for a user; the build fails.
Test: `backend/tests/Rules/R10Test.php`: calls `JournalEntry::create()` and `JournalLine::create()` from a test outside the service and expects an exception; makes a post throw half-way, then calls `JournalEntry::create()` again in the same process and expects it still refused. Architecture test `backend/tests/Arch/PostingGatewayTest.php`: a Pest `arch()` rule that only `App\Modules\Accounting\Services\PostingService` uses the journal models' write methods, plus a static scan that fails on `journal_entries` or `journal_lines` inside `DB::table(`, `insert`, `update` or `delete` strings anywhere else in `app/`.
Package: PK-05

### R-11 Everything is audit-logged, and the log never changes

Statement: Every create, change, state change (post, reverse, approve, lock, unlock, close), sign-in, failed sign-in, sign-out, export and import writes an `audit_logs` row with who, when, and the values before and after; no row of the audit log is ever changed or deleted.
Enforced in: the `AuditLogger` helper (called by every service inside its transaction, so a rolled-back action leaves no log and a logged action always happened); model (the audit-log model throws on `update` and `delete`); no route changes the log (only `GET` routes exist for it); production database user (granted `INSERT` and `SELECT` only on `audit_logs`, set up in PK-12).
Error: None for a user (no endpoint can change the log; the model throws).
Test: `backend/tests/Rules/R11Test.php`: for each audited action, runs it and checks exactly one new row with the right `event`, `auditable_type`, `auditable_id`, `old_values` and `new_values`, and no password or two-factor secret in them; calls `update()` and `delete()` on an audit row and expects an exception; checks no `PUT`, `PATCH` or `DELETE` route exists for the log.
Package: PK-03

### R-12 Nothing with history is deleted

Statement: A record that anything points at, or that has ever been posted or approved, is never deleted; it is switched off with `is_active` (or keeps its state), and only drafts and records nothing points at may be deleted.
Enforced in: database constraint (every foreign key is `ON DELETE RESTRICT`, database section 1; no soft deletes); the service of each `DELETE` endpoint (checks for references first and answers with the error, not a database exception); Policy (`delete` only for drafts and unused records, conventions C4).
Error: 409 `has_history`.
Test: `backend/tests/Rules/R12Test.php`: deletes an account with a posted line, a partner with an invoice, a currency with a rate, a user who created an entry, a tax used on a line, a cash account with a voucher, a branch with documents; each gets 409 and the row stays; deleting a never-used account succeeds.
Package: PK-01 (users and branches; each later package adds its tables to the test)

---

## 2. Validation rules

### V-01 Account code is unique

Statement: No two accounts of one company have the same `code`.
Enforced in: Form Request (`unique` within the company); database constraint (unique `(tenant_id, code)` on `accounts`).
Error: 422 `account_code_taken`, field code.
Test: `backend/tests/Feature/Accounting/AccountsTest.php` › `V-01 refuses a second account with the same code`: creates `1100` twice in one company (refused) and once in another company (accepted).
Package: PK-04

### V-02 A parent is a group account of the same type

Statement: An account's parent, when set, is a group account (`is_group = 1`) of the same company and the same `type`, and the tree has no loop.
Enforced in: Form Request (parent exists in the company, is a group, has the same type); the account service (refuses a parent that is the account itself or one of its children; sets `level`).
Error: 422 `invalid_parent`, field parent_id.
Test: `AccountsTest.php` › `V-02 refuses a parent that is final, of another type, or a child`: picks a final account, a revenue group under an asset, and the account's own child as parent.
Package: PK-04

### V-03 An account with posted lines keeps its nature

Statement: An account that has a booked line cannot become a group account, change `type`, `normal_balance` or `currency_id`; and, so that the year close can run in the base currency, only an asset or liability account may be limited to one currency.
Enforced in: the account service (checks for booked lines before saving a change to those fields); Form Request (`currency_id` is accepted only when `type` is `asset` or `liability`).
Error: 409 `account_has_postings`; 422 `account_currency_not_allowed`, field currency_id.
Test: `AccountsTest.php` › `V-03 keeps type, group flag and currency of an account with postings`: posts a line, then tries each change; also creates a revenue account limited to USD (refused).
Package: PK-05 (it needs `journal_lines`; PK-04 builds the account form without the check)

### V-04 An inactive account accepts no new line

Statement: A switched-off account cannot be chosen on a new or edited draft line, invoice line, tax, cash account, partner or voucher; lines posted before it was switched off stay.
Enforced in: Form Request of every form that names an account (the account must be active); R-05 refuses it again at posting with the same code.
Error: 422 `account_inactive`, field of the account.
Test: `backend/tests/Feature/Accounting/JournalEntriesTest.php` › `V-04 refuses an inactive account on a draft line`: switches an account off and saves a draft line, an invoice line and a voucher counter account on it.
Package: PK-05

### V-05 Fiscal years and their periods

Statement: Fiscal years of a company do not overlap, and a new year does not start before the end of a closed year of the company (a closed year's closing entry has already carried the balances before it, and a closed year never reopens, decision 137); a year starts on the first day of a month, ends on the last day of a month and lasts 1 to 12 months; its periods are made by the server, one per month, and cover it with no gap and no overlap.
Enforced in: Form Request (start on day 1, end on a month end, at most 12 months); the fiscal-year service (refuses an overlap, then a start on or before the end of a closed year, under the lock on the company's row that the year close also takes first (decision 94), so a create and a close run one after the other; creates the periods and the seven `document_sequences` rows in the same transaction); there is no endpoint that creates or changes a period's dates.
Error: 422 `fiscal_year_overlap`, field start_date; 422 `fiscal_year_before_closed`, field start_date; 422 `fiscal_year_invalid_range`, field end_date.
Test: `backend/tests/Feature/Accounting/FiscalYearsTest.php` › `V-05 refuses overlapping years and makes gap-free periods`: creates 2026, then a year from 1 June 2026 (refused), one of 13 months (refused), one starting on the 15th (refused); checks 2026 has 12 periods whose dates join day to day; `V-05 refuses a year before a closed year`: closes 2026, then a year 2025 is refused with nothing written (no year, no period, no numbering row) and 2027 is created.
Package: PK-04

### V-06 Periods lock in order

Statement: A period locks only when every earlier period of its year is locked; only the last locked period of an open year can be unlocked.
Enforced in: the period-lock service; Policy (`periods.lock` ability, conventions C5).
Error: 409 `period_lock_order`.
Test: `backend/tests/Feature/Accounting/PeriodsTest.php` › `V-06 locks in order and unlocks only the last`: locks March before February (refused), locks January to March, unlocks February (refused), unlocks March (accepted); unlocks a period of a closed year (refused).
Package: PK-04

### V-07 A year closes only when it is ready

Statement: A fiscal year closes only when all its periods are locked, its trial balance balances and every earlier year of the company is closed (`PK-05-P1-01`); closing posts the closing entry of section 4 and sets `status`, `closed_at`, `closed_by` and `closing_entry_id` in one transaction, and a closed year does not reopen in version 1.
Enforced in: the year-close service (checks the periods and the trial balance under a lock on the year, then calls PostingService with `type = 'closing'`).
Error: 409 `year_close_blocked`.
Test: `FiscalYearsTest.php` › `V-07 closes only a fully locked, balanced year`: closes with one open period (refused); closes a ready year and checks revenue and expense accounts are zero for the year and `retained_earnings` took the difference; closes it again (refused).
Package: PK-05

### V-08 Exchange rates

Statement: A rate is above zero, there is at most one per currency and date, no rate is stored for the base currency, and the base currency always counts at rate 1.
Enforced in: Form Request (`rate > 0`, the currency is not the base currency, unique per currency and date; a journal line's foreign rate above zero, the rate of a base-currency line not checked because it becomes 1); database constraint (check `rate > 0`, unique `(tenant_id, currency_id, rate_date)`); PostingService (sets rate 1 on every base-currency line, whatever was sent).
Error: 422 `rate_invalid`, field rate or currency_id; 422 `rate_date_taken`, field rate_date.
Test: `backend/tests/Feature/Accounting/ExchangeRatesTest.php` › `V-08 refuses zero, duplicate and base-currency rates`: sends `0`, `-1`, two rates for USD on one date, and a rate for ILS; posts an ILS line with rate `2` and checks it was stored with rate 1.
Package: PK-04

### V-09 The base currency is fixed after the first entry

Statement: A company's base currency (`tenants.base_currency_code` and the `is_base` currency) cannot change once the company has a booked entry, nor while it has a draft entry or a draft invoice (a draft's base-currency lines would post at rate 1 under a new base; owner point 21 of `PK-05-P3-03`, decision 156 for invoices), and the base currency cannot be switched off.
Enforced in: the company-settings service and the currency service (check for any booked entry, draft or invoice first, under the company row that posting and saving a draft also lock).
Error: 409 `base_currency_locked`.
Test: `backend/tests/Feature/Accounting/CurrenciesTest.php` › `V-09 keeps the base currency after the first posting`: changes the base to USD before any entry (accepted), posts an entry, changes it back (refused), switches ILS off (refused).
Package: PK-05 (it needs `journal_entries`; the currency table is PK-01's)

### V-10 A line has one side

Statement: Every line has a debit above zero or a credit above zero, never both and never neither.
Enforced in: Form Request (exactly one of `debit`, `credit` above zero); database constraint (`journal_lines` check `debit >= 0 AND credit >= 0 AND NOT (debit > 0 AND credit > 0)`); PostingService (refuses a line with both zero, which the check alone allows).
Error: 422 `line_amount_invalid`, field lines.n.debit.
Test: `JournalEntriesTest.php` › `V-10 refuses a line with both sides, no side or a negative side`: saves lines (100, 100), (0, 0) and (−5, 0).
Package: PK-05

### V-11 A draft may be unbalanced

Statement: A draft journal entry may be saved with unequal sides or a single line, so work can be kept; only posting asks for balance (R-01).
Enforced in: Form Request of the draft (does not compare the sides); PostingService (applies R-01 at posting).
Error: None when saving a draft; posting it returns 422 `entry_unbalanced` (R-01).
Test: `JournalEntriesTest.php` › `V-11 saves an unbalanced draft and refuses to post it`: saves a draft with debit 100 and credit 90 (201), then posts it (422 from R-01).
Package: PK-05

### V-12 The date falls in an open period of an open year

Statement: The date of an entry or a document lies inside a period of a fiscal year of the company, the year is open, and the period is open (R-03 covers the locked period).
Enforced in: Form Request (a period contains the date); PostingService (finds the period, sets `fiscal_year_id` and `period_id`, refuses a closed year).
Error: 422 `date_outside_fiscal_year`, field of the date; 409 `year_closed`.
Test: `JournalEntriesTest.php` › `V-12 refuses dates outside any year and in a closed year`: posts an entry dated before the first year, and one dated in a closed year.
Package: PK-05

### V-13 A line's account and cost center are usable

Statement: A line's account and cost center (when set) are final, active and of this company; a manual or opening entry does not post to the cheque accounts, which only vouchers and cheque events move.
Enforced in: Form Request (the account and cost center exist in the company, are final and active; for `manual` and `opening` entries, the account has no `system_key` among the cheque accounts); PostingService (checks again at posting).
Error: 422 `account_not_postable`, `cost_center_not_postable` or `account_reserved`, field lines.n.account_id or lines.n.cost_center_id.
Test: `JournalEntriesTest.php` › `V-13 refuses group, inactive and foreign cost centers and the cheque accounts`: uses a group cost center, a switched-off one, another company's id, and a manual line on `notes_receivable`.
Package: PK-05

### V-14 Line currency and rate

Statement: When an account is limited to one currency, every line on it is in that currency; a line not in the base currency has an exchange rate above zero.
Enforced in: Form Request (compares `currency_id` with the account's `currency_id`; `exchange_rate` required and above zero when the currency is not the base); the invoice service (every account an invoice's entry will use, at saving and at approval: each line's account, the account of each line's tax and the partner's control account, each open to any currency or limited to the invoice's; decision 104); PostingService (checks again); database constraint (`exchange_rate > 0`).
Error: 422 `line_currency_mismatch`, field lines.n.currency_id (on an invoice items.n.account_id, items.n.tax_id or partner_id); 422 `rate_required`, field lines.n.exchange_rate (on an invoice exchange_rate).
Test: `JournalEntriesTest.php` › `V-14 matches the account currency and asks for a rate`: posts an ILS line on a USD-only bank account, and a USD line with no rate.
Package: PK-05

### V-15 A control-account line names its partner

Statement: A line on a control account names a partner, and that account is the partner's own receivable or payable account; a voucher's counter account is never a control account.
Enforced in: Form Request (journal lines, invoices and vouchers: `partner_id` required on a control account, the account equals the partner's control account; counter account not a control account); PostingService (checks again). A control account is any account a partner of the company names in `receivable_account_id` or `payable_account_id`, and always `receivables` and `payables`.
Error: 422 `partner_required` or `partner_account_mismatch`, field lines.n.partner_id or counter_account_id; a switched-off partner on a manual line is 422 `validation_failed`, field lines.n.partner_id (no code of its own).
Test: `backend/tests/Feature/Accounting/JournalEntriesTest.php` › `V-15 asks for the partner on control accounts`: a manual line on `receivables` with no partner; a line on `receivables` naming a supplier whose control account is `payables`; a receipt voucher with counter account `receivables`.
Package: PK-06 (it adds `journal_lines.partner_id`)

### V-16 Reversing an entry

Statement: A booked entry is reversed at most once, by a reversing entry dated in an open period on or after the original's date (an `opening` entry on its own date only, so the months between never hold two opening balances, decision 107); an entry made by a document (an invoice, a voucher, a cheque event or a year close) is reversed only through its document, never from the journal screen.
Enforced in: PostingService (`reverse()` refuses `status = 'reversed'`, a source document, a date before the original, and for an `opening` entry any date but its own, 422 `validation_failed` on `entry_date` (added by PK-11); R-03 for the period); database constraint (unique `(tenant_id, reversal_of_id)`); Policy (`journal.reverse`).
Error: 409 `already_reversed`; 409 `reverse_through_document`; 409 `period_locked` (R-03).
Test: `JournalEntriesTest.php` › `V-16 reverses once and never a document's entry`: reverses a manual entry twice (second refused), reverses an invoice's entry from `/journal-entries/{id}/reverse` (refused), dates a reversal in a locked period (refused); reverses two at once in parallel and checks only one reversal exists.
Package: PK-05 (PK-07 and PK-08 add their documents to the test)

### V-17 Partners

Statement: A partner's code is unique in the company; a partner is a customer, a supplier or both, and has the control account its kind needs; a control account does not change once the partner has booked lines.
Enforced in: Form Request (unique code, at least one kind, the control accounts are final active asset (receivable) or liability (payable) accounts); database constraint (unique `(tenant_id, code)`, the three checks on `partners`); the partner service (refuses changing a control account when booked lines name the partner).
Error: 422 `partner_code_taken`, field code; 422 `partner_kind_required`, field is_customer; 409 `partner_has_postings`.
Test: `backend/tests/Feature/Trade/PartnersTest.php` › `V-17 keeps codes unique, kinds set and control accounts fixed`: duplicate code; neither kind; changes the receivable account of a customer with an approved invoice.
Package: PK-06

### V-18 Taxes

Statement: A tax rate is from 0 to 100; its sales account is a final liability account and its purchase account a final asset account, both active and of this company.
Enforced in: Form Request; database constraint (`taxes` check `rate >= 0 AND rate <= 100`).
Error: 422 `tax_rate_invalid`, field rate; 422 `tax_account_invalid`, field sales_account_id or purchase_account_id.
Test: `backend/tests/Feature/Accounting/TaxesTest.php` › `V-18 refuses bad rates and accounts`: rates `-1` and `100.0001`; a group account; a revenue account as the sales account.
Package: PK-06

### V-19 Cash accounts

Statement: A cash account's ledger account is a final, active asset account of this company, used by no other cash account, and limited to the cash account's currency.
Enforced in: Form Request (account type, final, active, `accounts.currency_id = currency_id`); database constraint (unique `(tenant_id, account_id)` on `cash_accounts`).
Error: 422 `cash_ledger_invalid`, field account_id; 422 `cash_ledger_taken`, field account_id.
Test: `backend/tests/Feature/Trade/CashAccountsTest.php` › `V-19 ties one cash account to one asset account in its currency`: a liability account; an account of any currency; an account already used by another cash box.
Package: PK-06

### V-20 Invoice lines

Statement: An invoice has at least one line; every quantity is above zero, every price zero or more, every discount from zero up to the line amount (`quantity × unit_price`); and an invoice is approved only when its `total` is above zero.
Enforced in: Form Request (lines, quantity, price, discount); database constraint (`invoice_items` checks); the invoice service (refuses approval of a zero total).
Error: 422 `invoice_lines_invalid`, field items or items.n.*.
Test: `backend/tests/Feature/Trade/InvoicesTest.php` › `V-20 refuses empty invoices and bad lines`: no lines; quantity 0; price −1; discount above the line amount; approval of an invoice whose only line has price 0.
Package: PK-07

### V-21 The partner fits the invoice

Statement: A sales invoice or sales return names an active customer, and a purchase invoice or purchase return an active supplier. A return keeps its original invoice's partner, which is not checked for being active again, so goods can be returned by a party switched off since (PK-07 section 7 point 12, for the accountant).
Enforced in: Form Request; the invoice service (checks again at approval, in case the partner changed).
Error: 422 `partner_kind_mismatch`, field partner_id; a partner that does not exist, or was deleted meanwhile, is `validation_failed` on the same field (decision 168).
Test: `InvoicesTest.php` › `V-21 needs an active customer for sales and an active supplier for purchases`: a supplier-only partner on a sales invoice; a switched-off customer; switches the customer off between saving and approving.
Package: PK-07

### V-22 The due date

Statement: An invoice's due date, when set, is not before its invoice date.
Enforced in: Form Request (`after_or_equal:invoice_date`); database constraint (`due_date IS NULL OR due_date >= invoice_date`).
Error: 422 `due_date_before_invoice`, field due_date.
Test: `InvoicesTest.php` › `V-22 refuses a due date before the invoice date`.
Package: PK-07

### V-23 The server calculates every total

Statement: Line amounts, tax and invoice totals are calculated by the server from quantity, price, discount and tax rate; any total sent by the client is ignored.
Enforced in: Form Request (accepts only the line inputs; `line_subtotal`, `tax_amount`, `line_total`, `subtotal`, `discount_total`, `tax_total`, `total`, `base_total`, `paid_amount` and `returned_total` are not in the allowed fields); the invoice service (calculates with the `Money` helper, rounding each line to the currency's places, conventions C2). With `prices_include_tax = 1`: gross = `round(quantity × unit_price − discount_amount)`, `tax_amount = round(gross × rate / (100 + rate))`, `line_subtotal = gross − tax_amount`, `line_total = gross`. Without it: `line_subtotal = round(quantity × unit_price − discount_amount)`, `tax_amount = round(line_subtotal × rate / 100)`, `line_total = line_subtotal + tax_amount`. A return line's amounts are V-25's shares instead. Totals are sums of the rounded lines.
Error: None (wrong totals are ignored, not refused).
Test: `InvoicesTest.php` › `V-23 ignores client totals and calculates its own`: sends `total: "1.0000"` with a line of 3 × 333.33 at 16% and checks `subtotal = "999.9900"`, `tax_total = "160.0000"`, `total = "1159.9900"`; repeats with tax-inclusive price 116.00 and checks 100.00 + 16.00.
Package: PK-07

### V-24 Only a draft document changes

Statement: Only a draft invoice or draft voucher is edited or deleted; an approved invoice changes only through a return, and a posted voucher only through a reversing voucher.
Enforced in: Policy (`update`, `delete` for drafts only; a voucher's reversal asks `vouchers.reverse`); the invoice and voucher services (check `status = 'draft'` under a row lock).
Error: 409 `document_not_draft`.
Test: `InvoicesTest.php` › `V-24 refuses to edit or delete an approved invoice`; `backend/tests/Feature/Trade/VouchersTest.php` › `V-24 refuses to edit or delete a posted voucher`.
Package: PK-07 (PK-08 adds vouchers)

### V-25 Returns

Statement: A return names an approved invoice (`approved`, `partially_paid` or `paid`) of the same partner and currency and the matching kind (a sales return for a sales invoice, a purchase return for a purchase invoice), dated on or after it; each return line names a line of that invoice, and the quantity returned of a line over all approved returns is not above the quantity sold.
Enforced in: Form Request; the return service (copies the original line's account, cost center, unit price, tax and tax rate, the original's partner, currency, `exchange_rate` and `prices_include_tax`; a `partner_id` or `currency_id` sent that is not the original's is refused with `return_source_invalid`, every other copied field sent is ignored (decision 159); takes a share of the line: the discount and `tax_amount` are each the original line's amount × (the quantity on its approved returns + this quantity) / its quantity, rounded, less what its approved returns already took; the gross is taken the same way, `round((the quantity on its approved returns + this quantity) × unit_price)` less the gross already taken (decision 159); without `prices_include_tax` `line_subtotal = gross − discount` and `line_total = line_subtotal + tax_amount`, with it `line_total = gross − discount` and `line_subtotal = line_total − tax_amount`, a net never below zero nor above what is left of the line's; so the first return takes `round(quantity × unit_price)` and `round(amount × returned quantity / quantity)` and the return that completes the line takes exactly what is left (PK-07 section 7 point 11, for the accountant); sums returned quantities and recalculates the shares at approval under a lock on the original invoice).
Error: 422 `return_source_invalid`, field original_invoice_id; 422 `return_quantity_exceeded`, field items.n.quantity.
Test: `backend/tests/Feature/Trade/ReturnsTest.php` › `V-25 returns no more than was sold`: returns from a draft invoice, from another partner's invoice, from a USD invoice in ILS; returns 3 of 5, then 3 more (refused), then 2 (accepted); approves two returns of the same line in parallel.
Package: PK-07

### V-26 A supplier's number is entered once

Statement: The supplier's own invoice number (`reference`) on a purchase invoice or purchase return is not entered twice for the same supplier.
Enforced in: Form Request (unique per company, type and partner when set); database constraint (unique `(tenant_id, type, partner_id, reference)`).
Error: 422 `supplier_reference_taken`, field reference.
Test: `InvoicesTest.php` › `V-26 refuses the same supplier number twice`: the same number for the same supplier (refused) and for another supplier (accepted).
Package: PK-07

### V-27 Voucher amount and allocations

Statement: A voucher's amount is above zero; the allocations together are not above it; a voucher with a partner names an active customer for a receipt or an active supplier for a payment.
Enforced in: Form Request; database constraint (`amount > 0`, `exactly one of partner_id and counter_account_id`); the voucher service (sums allocations at posting).
Error: 422 `voucher_amount_invalid`, field amount; 422 `allocation_exceeds_voucher`, field allocations; 422 `partner_kind_mismatch`, field partner_id.
Test: `VouchersTest.php` › `V-27 refuses zero amounts and over-allocation`: amount 0; amount 100 with allocations 60 + 50; a receipt from a supplier-only partner.
Package: PK-08

### V-28 What an allocation may settle

Statement: An allocation is not above the invoice's open balance, and the invoice is approved or partly paid, of the voucher's partner and currency, of the matching kind (a receipt settles sales invoices, a payment settles purchase invoices), and dated on or before the voucher; the invoice may be of any branch (decision 105).
Enforced in: Form Request; the voucher service (reads the invoice with `SELECT … FOR UPDATE` at posting and checks the open balance again, so two vouchers cannot settle the same money).
Error: 422 `allocation_exceeds_balance`, field allocations.n.amount; 422 `allocation_invoice_invalid`, field allocations.n.invoice_id.
Test: `VouchersTest.php` › `V-28 settles only the open balance of a matching invoice`: allocates 1,200 to an invoice of 1,160; a receipt against a purchase invoice; another partner's invoice; a JOD invoice from a USD voucher; an invoice dated after the voucher; two vouchers of 1,000 against an invoice of 1,160 posted in parallel (one refused).
Package: PK-08

### V-29 Cash account currency and cash boxes

Statement: A voucher's cash account, and the bank of a cheque event, is in the voucher's currency; a cash box (`type = 'cash'`) never goes below zero, on the date of the movement or on any later date. A bank account may.
Enforced in: Form Request (currency); PostingService (for any entry that credits the ledger account of a cash box, it checks, under a lock on that account, that the running balance in the account's currency from the entry date onward stays at zero or above).
Error: 422 `cash_currency_mismatch`, field cash_account_id; 409 `cash_box_negative`.
Test: `VouchersTest.php` › `V-29 matches currencies and keeps cash boxes at zero or above`: a USD voucher through an ILS box; a payment of 600 from a box holding 500; a back-dated payment of 300 that would make an earlier day negative; the same payment from a bank (accepted); a manual entry crediting the box below zero.
Package: PK-08 (the cash-box check in PostingService is added in PK-06 with `cash_accounts`)

### V-30 Cheques

Statement: Every cheque has a number, a bank name, a due date not before its voucher's date and an amount above zero; a voucher paid by cheque names a partner, and its cheques add up to its amount; an outgoing cheque names the bank account it is drawn on, and its number is used once on that bank while the cheque is not returned (decision 105).
Enforced in: Form Request; database constraint (`amount > 0`, `direction = 'incoming' OR cash_account_id IS NOT NULL`, `cheque_number`, `bank_name`, `due_date` not null, unique `(tenant_id, issued_bank_id, cheque_number)`); the voucher service (sums the cheques and checks the due dates and the outgoing numbers at posting).
Error: 422 `cheques_total_mismatch`, field cheques; missing fields, a due date before the voucher's and an outgoing number already used on its bank by a cheque not returned give 422 `validation_failed`, field cheques.n.field.
Test: `backend/tests/Feature/Trade/ChequesTest.php` › `V-30 needs complete cheques that add up`: a cheque without a number; two cheques of 400 on a voucher of 1,000; a cheque voucher with a counter account and no partner; a cheque due before its voucher; an outgoing number twice on one bank.
Package: PK-08

### V-31 Cheques move along their path

Statement: An incoming cheque moves only `in_hand → deposited → collected` or `deposited → bounced`; an outgoing cheque only `issued → cleared` or `issued → returned`; `collected`, `bounced`, `cleared` and `returned` are final; each event is dated on or after the one before it (a deposit may come before the due date); a collection uses the bank of the deposit and a clearing the bank the cheque is drawn on; a voucher paid by cheque is never reversed, because its cheques undo it.
Enforced in: the cheque service (a transition table in the cheque-status enum; reads the cheque with `SELECT … FOR UPDATE`); Form Request (the date, and a bank account for `deposited` only); the voucher service (refuses reversing a cheque voucher).
Error: 409 `cheque_transition_invalid`; 422 `cheque_event_date_invalid`, field event_date; 409 `voucher_has_cheques`.
Test: `ChequesTest.php` › `V-31 follows the allowed path in date order`: collects a cheque in hand; bounces a collected cheque; deposits a cheque twice in parallel (one refused); dates a collection before its deposit; reverses a cheque voucher.
Package: PK-08

### V-32 Users

Statement: A user's email is unique across the platform; a company always keeps at least one active user with the role `owner`, and the user who registered it (`is_owner = 1`) cannot be switched off or given another role; the number of active users, and of active branches, stays within the current plan's `max_users` and `max_branches`.
Enforced in: Form Request (`unique` email, lower-cased); database constraint (unique `email`); the user service (checks the owners and the limits under a lock on the company's users).
Error: 422 `email_taken`, field email; 409 `last_owner`; 409 `plan_limit_reached`.
Test: `backend/tests/Feature/Core/UsersTest.php` › `V-32 keeps emails unique, the owner in place and the plan limit`: an email used in another company; switches off the registering owner; changes the only owner's role; adds a third user on a plan with `max_users = 2`.
Package: PK-02 (email is PK-01's; the plan limits are added in PK-10)

### V-33 A read-only company

Statement: When the current subscription is `expired` or `suspended`, or a `trial` or paid period is past its end before the hourly job marks it, the company can sign in and read, but every write is refused, for every role, except the subscription routes, data export, the e-mail verification resend (`POST /api/v1/email/verification-notification`), and the user's own account security: the password, two-factor and sessions routes (`/api/v1/me/password`, `/api/v1/me/two-factor`, `/api/v1/me/sessions`), because security must not depend on paying (owner's decision 3).
Enforced in: middleware (on every `POST`, `PUT`, `PATCH` and `DELETE` route under `/api/v1`, except the subscription routes, sign-out, export, the verification resend and the user's own password, two-factor and sessions routes, it reads the current subscription row, before any ability check).
Error: 423 `company_read_only`.
Test: `backend/tests/Feature/Platform/SubscriptionTest.php` › `V-33 makes an expired company read-only`: expires the subscription, then for every write route expects 423, and for `GET` routes, export, the subscription routes, the verification resend and the user's own password, two-factor and sessions routes expects success.
Package: PK-10

### V-34 Imported opening balances

Statement: An opening-balance file is posted whole or not at all: every row names an existing, final, active account of the company (never a cheque account), control-account rows name a partner (V-15), the debits equal the credits, and the fiscal year is the company's first booked year: no booked entry is dated before its start, and no year of the company has an opening entry that is still live (an opening entry that was reversed does not count; decision 107).
Enforced in: the import service (validates every row first, collects every error by row number, then posts one `opening` entry through PostingService in one transaction); Policy (`data.import`).
Error: 422 `import_invalid`, with errors keyed by row number.
Test: `backend/tests/Feature/Platform/ImportTest.php` › `V-34 refuses the whole file when one row is wrong`: a file of 50 rows with one unknown account code, one with a group account, one that does not balance by 0.01, one with a row on `notes_receivable`; each leaves no entry and no row written; a correct file posts one entry; a second file is refused until that entry is reversed, and then accepted.
Package: PK-11

---

## 3. Security baseline

Every route and screen meets these twelve items. Each has a **Check** line, which is the line a session copies into its checklist for a new route or screen.

### SB-01 Sign-in required

Statement: Every route requires a signed-in user, except this public list: `GET /sanctum/csrf-cookie`, `POST /api/v1/register`, `POST /api/v1/login`, `POST /api/v1/two-factor-challenge` (only after a correct password), `POST /api/v1/forgot-password`, `POST /api/v1/reset-password`, `GET /api/v1/email/verify/{id}/{hash}` (signed URL), `GET /up` (health); a user of a company that the platform owner suspended (`tenants.status = 'suspended'`) cannot sign in, and the platform routes require `is_platform_owner = 1`.
Enforced in: middleware (`auth:sanctum` on the `/api/v1` group; a tenant-status middleware; a platform-owner middleware on `/api/v1/platform`).
Error: 401 `unauthenticated`; 403 `company_blocked`.
Test: `backend/tests/Feature/Security/AuthenticationTest.php` › `SB-01 every route but the public list needs sign-in`: walks `route:list` and calls each route without a session, expecting 401 except the list; signs in a user of a suspended company.
Package: PK-01
Check: The new route is inside the `auth:sanctum` group, or it is added to the public list above in this file.

### SB-02 Every endpoint is authorized by an ability

Statement: Every controller action calls a policy, and the policy checks an ability of conventions C5, never a role name.
Enforced in: Policy (one per model); controller (`authorize()` first, conventions C3); architecture test (a static scan of `app/Modules/*/Policies` refuses `role`, `key ===` or role names).
Error: 403 `forbidden`.
Test: `backend/tests/Feature/Security/AuthorizationTest.php` › `SB-02 every action is refused to a role without the ability`: for every route and each of the four roles, compares the answer with the C5 table; `backend/tests/Arch/PolicyTest.php` checks that every controller method calls `authorize`.
Package: PK-02
Check: The action calls `$this->authorize()` with a policy method that checks an ability from conventions C5, and the four-role test row is added.

### SB-03 Every query is limited to the company

Statement: Every query and every route parameter is resolved inside the current company; a row of another company answers 404.
Enforced in: the `BelongsToTenant` scope and route model binding (R-08); Form Request (`exists` and `unique` include the company).
Error: 404 `not_found`.
Test: `backend/tests/Rules/R08Test.php` (shared with R-08); every endpoint also has its own other-company test (conventions C3).
Package: PK-01
Check: The model uses `BelongsToTenant`, every `exists` and `unique` rule names `tenant_id`, and the endpoint has an other-company test that expects 404.

### SB-04 All input passes a Form Request

Statement: Every route that takes input validates it in a Form Request that lists every accepted field; models list `$fillable`, never `$guarded = []`; `tenant_id`, totals, numbers, statuses and `*_by` fields are never accepted from input.
Enforced in: Form Request; model (`$fillable`); architecture test (`backend/tests/Arch/InputTest.php`: every controller method with input takes a Form Request; no model has `$guarded = []`; no `$request->all()` or `$request->input()` without a key).
Error: 422 `validation_failed`, with errors by field.
Test: `backend/tests/Feature/Security/MassAssignmentTest.php` › `SB-04 ignores fields that are not listed`: sends `tenant_id`, `status`, `number` and `total` on every create route and checks none was stored.
Package: PK-00 (the architecture test; PK-01 the first requests)
Check: The route takes a Form Request whose `rules()` lists every field, and the model's `$fillable` holds nothing a user must not set.

### SB-05 Rate limits

Statement: Sign-in allows 5 tries a minute per email and IP; registration 5 an hour per IP (screens S1, point 6); the email verification link 3 resends per 15 minutes per user (screens S1-06); password reset 3 requests per 15 minutes per email; the two-factor code 5 tries a minute per user (on the sign-in challenge, the user waiting in the session, or the IP when there is none; decision 49); the API 120 requests a minute per user; a PDF export (`GET /api/v1/accounts/export?format=pdf` and `GET /api/v1/journal-entries/{id}/export?format=pdf` and `GET /api/v1/reports/general-ledger/export?format=pdf`, `GET /api/v1/invoices/{id}/export?format=pdf` and `GET /api/v1/invoices/print`, the named limiter `pdf-export`, one count for all five) 5 a minute per user (AUDIT-FX-02, PK-05-P3-07, PK-05-P3-10, PK-07-P3-05); an Excel export (`GET /api/v1/accounts/export`, `GET /api/v1/reports/general-ledger/export`, `GET /api/v1/journal-entries/export`, `GET /api/v1/partners/export`, `GET /api/v1/invoices/export` and `GET /api/v1/platform/companies/export`, the named limiter `excel-export`, one count for all six) 20 a minute per user; the two counts are apart, every route that ends in `/export` is under both limiters, whichever formats it answers, and each request counts in one of them only: as a PDF when `format` is `pdf`, as an Excel otherwise (decision 160); an attachment sent (`POST /api/v1/attachments`, the named limiter `upload`) 30 a minute per user, refused ones counted (decision 161); the data export of PK-11 5 a day per company; the renewal request of S5-01 (`POST /api/v1/subscription/renewal-request`, the named limiter `renewal`) 3 in 24 hours per company from the first request, counting only users who hold `subscription.manage` (decision 108).
Enforced in: middleware (Laravel `throttle` with named limiters defined in one place).
Error: 429 `too_many_attempts`, with a Retry-After header; a wrong two-factor code is 422 `two_factor_invalid`, field code.
Test: `backend/tests/Feature/Security/RateLimitTest.php` › `SB-05 limits sign-in, registration, verification, reset, two-factor and API calls`: sends 6 sign-ins in a minute (the 6th gets 429), and the same for each limiter; the two-factor code counts its tries across sessions of one user (5 wrong codes from 5 sessions, the 6th gets 429, decision 49), and the reset tries count apart from the link requests; `backend/tests/Feature/Accounting/AccountsExportTest.php` › `a PDF export is limited to 5 a minute per user, with the Arabic 429; Excel and another user are not counted`; `RateLimitTest.php` › `SB-05 limits Excel exports to 20 a minute per user, one count for every Excel export, with the Arabic 429`, `SB-05 counts an export in one limiter only, by its format however it is sent` and `SB-05 every route that ends in /export is under pdf-export and excel-export, and every /print under pdf-export`; `UploadTest.php` › `SB-05 limits uploads to 30 a minute per user`.
Package: PK-01
Check: A new route that sends mail, checks a secret or does heavy work has a named limiter: a route that ends in `/export` is under `pdf-export` and `excel-export`, one that ends in `/print` under `pdf-export`; a route that takes a document's file is under `upload`; every other route is under the API limiter alone.

### SB-06 Cookies, CSRF and CORS

Statement: Sign-in uses the Sanctum cookie session with CSRF protection; cookies are `HttpOnly`, `Secure` and `SameSite=Lax`; CORS allows only the frontend's origin, with credentials.
Enforced in: middleware (Sanctum `EnsureFrontendRequestsAreStateful`, CSRF); configuration (`config/session.php`, `config/cors.php`, read from the environment).
Error: 419 `csrf_mismatch`.
Test: `backend/tests/Feature/Security/SessionTest.php` › `SB-06 refuses requests without CSRF and from other origins`: a `POST` without the XSRF token; a preflight from another origin; checks the cookie flags on the sign-in response.
Package: PK-01
Check: The route is under the stateful API group (no CSRF exception), and no new origin was added to CORS.

### SB-07 Passwords and sessions

Statement: Passwords are hashed with bcrypt, at least 10 characters with letters and numbers and at most 72 bytes (bcrypt reads no more; decision 48), and checked against known breached passwords in production; after 5 failed sign-ins in a row (a wrong two-factor code at sign-in is a failed sign-in, decision 49) the user is locked for 15 minutes (`failed_login_count`, `locked_until`), and when the lock ends the count starts again from zero, so one failure after a lock does not lock again (decision 47); changing or resetting a password ends the user's other sessions, and switching a user off ends all of them; when the company setting `require_two_factor` is on, a user without confirmed two-factor (`two_factor_confirmed_at` NULL) is refused on every company route except sign-out (`POST /api/v1/logout`), `GET /api/v1/me` and the two-factor setup routes (`POST /api/v1/me/two-factor`, `POST /api/v1/me/two-factor/confirm`) (owner's decision 6).
Enforced in: Form Request (the shared `PasswordRule`: `Password::min(10)->letters()->numbers()`, at most 72 bytes, `->uncompromised()` in production); the sign-in service (counts failures, locks, resets on success and when a lock ends); the password and user services (delete the user's other `sessions` rows); middleware `EnsureTwoFactor` on the company routes, after the company middleware (reads the setting and the signed-in user).
Error: 422 `password_weak`, field password (a password over 72 bytes has its own message, decision 48); 422 `invalid_credentials`, field email; 429 `account_locked`; 403 `two_factor_required`.
Test: `SessionTest.php` › `SB-07 locks after five failures and ends sessions on password change`: five wrong passwords then the right one (429); two browsers signed in, a password change in one, the other gets 401; checks the stored password is a bcrypt hash; `LoginTest.php` › `one wrong password after a lock ends does not lock again` and `RegistrationTest.php` › `refuses a password longer than 72 bytes with password_weak` (decisions 47 and 48, `PK-02-P3-05`); `TwoFactorTest.php` › `SB-07 refuses every company route to a user without two-factor when the company requires it`: walks the route table and expects 403 `two_factor_required` on every company route except the exempt ones.
Package: PK-01 (sign-in and lockout; PK-02 the password change and switching users off, and decisions 47 and 48 in `PK-02-P3-05`; PK-03 the two-factor requirement)
Check: A new place that sets a password uses the shared password rule, and a new place that changes access ends the affected sessions.

### SB-08 Responses list their fields

Statement: Every response goes through an API Resource that lists its fields; no password, hash, token, two-factor secret, recovery code or internal error text leaves the server; production errors show only the Arabic message and the `code`.
Enforced in: API Resource (conventions C3); the exception handler (maps exceptions to the shapes of conventions C4 and hides the rest); configuration (`APP_DEBUG=false`); architecture test (no controller returns a model or array directly).
Error: 409 `state_conflict` for a 409 raised without a rule's own code (a real conflict is raised with its rule's code); a 423 raised without a code answers `company_read_only`; an unexpected error is 500 with a generic Arabic message and no detail.
Test: `backend/tests/Feature/Security/ResponseTest.php` › `SB-08 leaks no secret and no internal error`: reads every resource of a seeded company and searches the JSON for the names `password`, `two_factor_secret`, `remember_token`, `token`; forces an exception and checks the body has no stack trace, class or SQL.
Package: PK-00
Check: The response is an API Resource whose `toArray()` lists its fields by hand, and none of them is a secret.

### SB-09 Uploads

Statement: An upload is a PDF, JPEG or PNG detected from its content, at most 5 MB, at most 10 files per document; it is stored on the private disk under the company's folder with a random name, and served only through an endpoint that authorizes the document it belongs to. The opening-balance file of V-34 is an `.xlsx` detected from its content, at most 2 MB, read without external entities and never stored (decision 107).
Enforced in: Form Request (`FileCheck`: the type and the structure from the content, 5 MB; decision 161; the import file through it with the `.xlsx` type and 2 MB); the attachment service (the same check, the count under the document's row lock, a random path under `tenant_id`); Policy (the document's `view` ability); configuration (the private disk has no public URL).
Error: 422 `file_invalid`, field file; an 11th file 422 `validation_failed`, field file.
Test: `backend/tests/Feature/Security/UploadTest.php` › `SB-09 refuses wrong files and serves only to the company`: a PHP file renamed `.pdf`; a 6 MB PDF; an 11th file; downloads company A's file as company B (404) and by its storage path (no route); `backend/tests/Feature/Core/AttachmentRaceTest.php` › `SB-09 two uploads at once never make an 11th file`.
Package: PK-07
Check: A new upload goes through the attachment service and its Form Request, and its download route authorizes the parent document.

### SB-10 No raw HTML, and the security headers

Statement: No text from user input is put on screen as raw HTML; every response carries `Content-Security-Policy`, `Strict-Transport-Security`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY` and `Referrer-Policy: same-origin`.
Enforced in: frontend lint (forbids `dangerouslySetInnerHTML` and `innerHTML`); middleware (a security-headers middleware on every response); the web server configuration in PK-12 (HSTS).
Error: None (a header, not a refusal).
Test: `backend/tests/Feature/Security/HeadersTest.php` › `SB-10 sets every security header`: checks the headers on an API response and on the frontend's `index.html`; a Playwright test (`frontend/e2e/partner-markup.spec.ts` › `SB-10 a partner named as markup shows as text and runs no script`) saves a partner named `<img src=x onerror=alert(1)>` and checks the page shows the text and runs no script.
Package: PK-00
Check: The screen shows user text only through React text nodes, and the lint passes with no new exception.

### SB-11 Security events are logged

Statement: Sign-in, failed sign-in (with the email tried, never the password), sign-out, password change and reset, two-factor on or off, role change, user switched on or off, export and import write an `audit_logs` row with the IP and user agent.
Enforced in: the `AuditLogger` helper called by the sign-in, user, role and data services (R-11).
Error: None (logging, not a refusal).
Test: `backend/tests/Feature/Security/SecurityLogTest.php` › `SB-11 logs every security event`: runs each event and checks one audit row with `event`, `ip_address` and `user_agent`, and no password in it.
Package: PK-03 (the log; PK-01 and PK-02 events are wired to it here)
Check: A new action that changes access, credentials or data leaving the company writes its audit row.

### SB-12 Secrets, debug and dependencies

Statement: Secrets live only in environment variables, never in the repository; debug is off in production; CI fails on a known vulnerability in PHP or JavaScript dependencies and on a secret found in the code.
Enforced in: configuration (`.env` ignored by git, `.env.example` has no values); CI (`composer audit`, `npm audit --audit-level=high`, a secret scanner); the deployment checklist in PK-12 (`APP_DEBUG=false`, `APP_ENV=production`).
Error: None at run time; the build fails.
Test: `scripts/check.sh` runs the audits and the secret scan; `backend/tests/Feature/Security/ConfigTest.php` › `SB-12 runs with debug off in production`: boots with `APP_ENV=production` and checks `app.debug` is false.
Package: PK-00
Check: No key, password or token was added to a committed file, and the dependency audit in CI is green.

---

## 4. Automatic entries

Accountant's review: week 7. Every entry below is built by the document's service and posted through `PostingService` in the document's transaction (R-04). Accounts are found by `system_key` (conventions C7), or read from the document's row as the "Read from" column says.

### 4.1 How the lines are built

- **One line per item.** An invoice gives one line per invoice item (so the cost center and description are kept) and one tax line per tax account (the items' tax amounts summed by account). A line with amount zero is left out (V-10).
- **Currency and rate.** Every line is in the document's currency at the document's `exchange_rate`, except the exchange-difference line and the `rounding` line, which are in the base currency at rate 1. Base amounts are rounded per line (conventions C2); a difference of rounding only goes to `rounding`, up to the limit of conventions C2, which grows with the lines, so an invoice or a return that balances in its own currency is never refused for rounding.
- **Control accounts.** "`receivables`" in the tables means the partner's `receivable_account_id`, which is the `receivables` system account unless the user picked another; the same for "`payables`" and `payable_account_id`. These lines carry `partner_id`.
- **Tax accounts.** "`vat_output`" means the line tax's `taxes.sales_account_id` and "`vat_input`" its `taxes.purchase_account_id`; the seed points them at those system accounts.
- **Entry head.** `type` is the document kind (`sales_invoice`, `purchase_invoice`, `sales_return`, `purchase_return`, `receipt`, `payment`, `cheque`, `closing`, `opening`, `reversal`), `source_type` and `source_id` name the document, `entry_date` is the document's date, `status` is `posted`, and the entry takes a `JV` number from the same series as manual entries.
- **The partner side of a voucher.** One line per allocation, at the allocated invoice's `exchange_rate`, and one line for the part not allocated, at the voucher's rate. The difference between the base amount of the cash side and the sum of the base amounts of the partner side, which is allocated amount × (voucher rate − invoice rate) up to rounding, is one more line on `fx_gain_loss` (a credit when it is a gain, a debit when it is a loss). No line is written when it is zero. This is the only place exchange differences are booked in version 1.
- **Cheque events** use the voucher's `exchange_rate` for the cheque side, so the cheque accounts clear exactly in base currency.

### 4.2 Sales invoice approved

| Side | Account | Partner | Amount | Read from |
| --- | --- | --- | --- | --- |
| Debit | `receivables` | the invoice's partner | the invoice total | `invoices.total`, `invoices.partner_id` |
| Credit | each line's account | | the line's net amount | `invoice_items.account_id`, `invoice_items.line_subtotal`, `invoice_items.cost_center_id` |
| Credit | `vat_output` | | the tax, summed by tax account | `invoice_items.tax_amount`, `taxes.sales_account_id` |

Document: `status` `draft → approved`; `number` taken from the `SI` series; `tax_rate` frozen; `journal_entry_id`, `approved_by`, `approved_at`, `base_total` set; `paid_amount` and `returned_total` are 0.

### 4.3 Purchase invoice approved

| Side | Account | Partner | Amount | Read from |
| --- | --- | --- | --- | --- |
| Debit | each line's account | | the line's net amount | `invoice_items.account_id`, `invoice_items.line_subtotal`, `invoice_items.cost_center_id` |
| Debit | `vat_input` | | the tax, summed by tax account | `invoice_items.tax_amount`, `taxes.purchase_account_id` |
| Credit | `payables` | the invoice's partner | the invoice total | `invoices.total`, `invoices.partner_id` |

Document: as 4.2, with the `PI` series.

### 4.4 Sales return approved

| Side | Account | Partner | Amount | Read from |
| --- | --- | --- | --- | --- |
| Debit | each line's account | | the returned line's net amount | return `invoice_items.account_id` (copied from `original_item_id`), `line_subtotal` |
| Debit | `vat_output` | | the returned tax | return `invoice_items.tax_amount`, `taxes.sales_account_id` |
| Credit | `receivables` | the partner | the return total | return `invoices.total` |

Document: the return goes `draft → approved` with an `SR` number; it is never paid. The original invoice's `returned_total` rises by the return's `total`, and its `status` is recalculated (4.15). The return posts to the original lines' accounts, not to a separate returns account, at the original invoice's rate. Its base amounts are rounded per line as every entry's (4.1), so one return of the whole invoice mirrors its entry exactly, the `rounding` line included (unless the account of a tax was changed since: a return posts its tax to the account the tax names now, decision 104); several partial returns add up to the invoice exactly in its currency, while their base amounts may differ from the invoice's by the roundings of each entry, a difference inside no entry that stays in the accounts' and the partner's base balance (decision 159, for the accountant).

### 4.5 Purchase return approved

| Side | Account | Partner | Amount | Read from |
| --- | --- | --- | --- | --- |
| Debit | `payables` | the partner | the return total | return `invoices.total` |
| Credit | each line's account | | the returned line's net amount | return `invoice_items.account_id`, `line_subtotal` |
| Credit | `vat_input` | | the returned tax | return `invoice_items.tax_amount`, `taxes.purchase_account_id` |

Document: as 4.4, with the `PR` series.

### 4.6 Receipt voucher, cash or bank, posted

| Side | Account | Partner | Amount | Read from |
| --- | --- | --- | --- | --- |
| Debit | the cash account's ledger account | | the voucher amount, at the voucher's rate | `cash_accounts.account_id`, `vouchers.amount`, `vouchers.exchange_rate` |
| Credit | `receivables` | the voucher's partner | each allocation at its invoice's rate, and the rest at the voucher's rate | `voucher_allocations.amount`, `invoices.exchange_rate` |
| Credit or debit | `fx_gain_loss` | | the base difference (4.1) | calculated |
| Credit (instead of the two above) | the counter account | | the voucher amount | `vouchers.counter_account_id` |

Document: `status` `draft → posted`; `number` from `RV`; `journal_entry_id`, `posted_by`, `posted_at`, `base_amount` set; each allocated invoice's `paid_amount` rises by its allocation and its `status` is recalculated (4.15).

### 4.7 Receipt voucher by cheque, posted

| Side | Account | Partner | Amount | Read from |
| --- | --- | --- | --- | --- |
| Debit | `notes_receivable` | | each cheque's amount, one line per cheque, at the voucher's rate | `cheques.amount`, `vouchers.exchange_rate` |
| Credit | `receivables` | the partner | as 4.6 | `voucher_allocations.amount`, `invoices.exchange_rate` |
| Credit or debit | `fx_gain_loss` | | the base difference (4.1) | calculated |

Document: as 4.6; each cheque is created `in_hand` with a `received` event (no entry of its own: `cheque_events.journal_entry_id` NULL). Invoices count as paid from now; a bounce undoes it (4.10).

### 4.8 Incoming cheque deposited

| Side | Account | Partner | Amount | Read from |
| --- | --- | --- | --- | --- |
| Debit | `cheques_under_collection` | | the cheque amount, at the voucher's rate | `cheques.amount`, `vouchers.exchange_rate` |
| Credit | `notes_receivable` | | the same | the same |

Document: `cheques.status` `in_hand → deposited`; `cheques.cash_account_id` set to the bank; a `deposited` event with the bank and the entry.

### 4.9 Incoming cheque collected

| Side | Account | Partner | Amount | Read from |
| --- | --- | --- | --- | --- |
| Debit | the bank's ledger account | | the cheque amount, at the voucher's rate | `cash_accounts.account_id` of `cheques.cash_account_id` |
| Credit | `cheques_under_collection` | | the same | `cheques.amount`, `vouchers.exchange_rate` |

Document: `cheques.status` `deposited → collected` (final); a `collected` event. Invoices do not change; they were settled by the voucher.

### 4.10 Incoming cheque bounced

| Side | Account | Partner | Amount | Read from |
| --- | --- | --- | --- | --- |
| Debit | `receivables` | the partner | the released parts, each at the rate the voucher used for it (4.16) | `voucher_allocations.released_amount` change, `invoices.exchange_rate`, `vouchers.exchange_rate` |
| Debit or credit | `fx_gain_loss` | | the exchange difference of the released parts, reversed | calculated |
| Credit | `cheques_under_collection` | | the cheque amount, at the voucher's rate | `cheques.amount`, `vouchers.exchange_rate` |

Document: `cheques.status` `deposited → bounced` (final); a `bounced` event with the reason in `notes`. The cheque's amount is released from the voucher's allocations in the order of 4.16 (`released_amount` rises), and each touched invoice's `paid_amount` falls and its `status` is recalculated, so the invoices are owed again. The voucher stays `posted`.

### 4.11 Payment voucher, cash or bank, posted

| Side | Account | Partner | Amount | Read from |
| --- | --- | --- | --- | --- |
| Debit | `payables` | the voucher's partner | each allocation at its invoice's rate, and the rest at the voucher's rate | `voucher_allocations.amount`, `invoices.exchange_rate` |
| Debit (instead of the line above) | the counter account | | the voucher amount | `vouchers.counter_account_id` |
| Debit or credit | `fx_gain_loss` | | the base difference (4.1) | calculated |
| Credit | the cash account's ledger account | | the voucher amount, at the voucher's rate | `cash_accounts.account_id`, `vouchers.amount` |

Document: as 4.6, with the `PV` series; a cash box may not go below zero (V-29).

### 4.12 Payment voucher by cheque, posted

| Side | Account | Partner | Amount | Read from |
| --- | --- | --- | --- | --- |
| Debit | `payables` | the partner | as 4.11 | `voucher_allocations.amount`, `invoices.exchange_rate` |
| Debit or credit | `fx_gain_loss` | | the base difference (4.1) | calculated |
| Credit | `notes_payable` | | each cheque's amount, one line per cheque, at the voucher's rate | `cheques.amount`, `vouchers.exchange_rate` |

Document: as 4.11; each cheque is created `issued`, drawn on its bank (`cheques.cash_account_id`), with an `issued` event and no entry of its own.

### 4.13 Outgoing cheque cleared

| Side | Account | Partner | Amount | Read from |
| --- | --- | --- | --- | --- |
| Debit | `notes_payable` | | the cheque amount, at the voucher's rate | `cheques.amount`, `vouchers.exchange_rate` |
| Credit | the bank's ledger account | | the same | `cash_accounts.account_id` of `cheques.cash_account_id` |

Document: `cheques.status` `issued → cleared` (final); a `cleared` event. A bank account may go below zero.

### 4.14 Outgoing cheque returned

| Side | Account | Partner | Amount | Read from |
| --- | --- | --- | --- | --- |
| Debit | `notes_payable` | | the cheque amount, at the voucher's rate | `cheques.amount`, `vouchers.exchange_rate` |
| Debit or credit | `fx_gain_loss` | | the exchange difference of the released parts, reversed | calculated |
| Credit | `payables` | the partner | the released parts, each at the rate the voucher used for it (4.16) | `voucher_allocations.released_amount` change, `invoices.exchange_rate` |

Document: `cheques.status` `issued → returned` (final); a `returned` event. Allocations are released as in 4.10, and the purchase invoices are owed again.

### 4.15 Voucher allocated to an invoice booked at another rate

The cash side is booked at the voucher's rate and the partner side at the invoice's rate, for the allocated amount. The difference, allocated amount × (voucher rate − invoice rate), is one more line on `fx_gain_loss`: a credit when it is a gain, a debit when it is a loss. For a payment the sign turns: paying fewer base units than were booked is a gain. Example 2 below shows it.

The invoice's state after any allocation, release or return is calculated, never typed, from its numbers in its own currency:

| Condition, checked in this order | `status` |
| --- | --- |
| `returned_total >= total` | `cancelled` |
| `paid_amount + returned_total >= total` | `paid` |
| `paid_amount > 0` | `partially_paid` |
| otherwise | `approved` |

`paid_amount` is always the sum of the invoice's live allocations (`amount − released_amount`), kept in the same transaction by the voucher and cheque services.

### 4.16 Reversing a voucher, and the order of release

A posted voucher paid in cash or by bank transfer is undone by a reversing voucher (`POST /vouchers/{id}/reverse`, ability `vouchers.reverse`, the owner's and the accountant's only, conventions C5): a new voucher row of the same type with `reversal_of_id`, dated on or after the original in an open period, with its own number from the same series. Its entry is the original entry with every debit and credit swapped, `type = 'reversal'`, `reversal_of_id` the original entry, and `source` the reversing voucher. In the same transaction the original voucher and its entry become `reversed`, every allocation's `released_amount` becomes its `amount`, and each invoice's `paid_amount` and `status` are recalculated. A voucher paid by cheque is not reversed; its cheques undo it (V-31).

When a cheque bounces or is returned, its amount is released from its voucher in this order: first the part of the voucher not allocated to any invoice, then the allocations in descending `voucher_allocations.id` (the last allocated first). Each released part is booked back at the rate the voucher used for it: the invoice's rate for an allocation, the voucher's rate for the part not allocated.

### 4.17 Year closed

| Side | Account | Partner | Amount | Read from |
| --- | --- | --- | --- | --- |
| Debit | each revenue account with a credit balance for the year (credit if its balance is a debit) | | its base balance for the year | `journal_lines` of booked entries with this `fiscal_year_id` |
| Credit | each expense account with a debit balance for the year (debit if its balance is a credit) | | its base balance for the year | the same |
| Credit or debit | `retained_earnings` | | the difference: the year's profit (credit) or loss (debit) | calculated |

Every line is in the base currency at rate 1; the entry is dated the year's `end_date`, `type = 'closing'`, source the fiscal year, and posted into the locked last period as the one exception of R-03. Document: `fiscal_years.status` `open → closed`, `closed_at`, `closed_by`, `closing_entry_id` set. A year with no revenue or expense gets no closing entry.

### 4.18 Opening balances imported

| Side | Account | Partner | Amount | Read from |
| --- | --- | --- | --- | --- |
| Debit | each row's account | the row's partner, on a control account | the row's opening debit | the import row: account code, partner code, currency, rate, debit |
| Credit | each row's account | the row's partner, on a control account | the row's opening credit | the import row: credit |
| Debit or credit | `opening_balances` | | only when the file has a row for it | the import row |

One `opening` entry, dated the first day of the fiscal year, with no source. The file must balance by itself (V-34), so the service adds no balancing line of its own: the user puts any amount they cannot place on a row for `opening_balances`, and the accountant clears it later. A company has at most one live opening entry, in its first booked year (V-34); it is corrected by reversing it from the journal screen, on its own date (V-16), and importing again.

### 4.19 Worked examples

#### Example 1 — Sales invoice of 1,000.00 ILS plus 16% VAT

Invoice `SI-2026-00001`, one line: quantity 1, unit price 1,000.00, discount 0, tax `VAT16`, base currency ILS, rate 1. Server totals (V-23): `subtotal` 1,000.00, `tax_total` 160.00, `total` 1,160.00, `base_total` 1,160.00.

| # | Account | Partner | Currency | Debit | Credit | Rate | Base debit | Base credit |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 1 | `receivables` | Customer A | ILS | 1,160.00 | | 1 | 1,160.00 | |
| 2 | Sales revenue (the line's account) | | ILS | | 1,000.00 | 1 | | 1,000.00 |
| 3 | `vat_output` | | ILS | | 160.00 | 1 | | 160.00 |
| | **Total** | | | | | | **1,160.00** | **1,160.00** |

After: invoice `approved`, `paid_amount` 0, open balance 1,160.00; Customer A owes 1,160.00 on `receivables`, which equals the account's movement.

#### Example 2 — Receipt of 1,160.00 USD for an invoice booked at 3.70, received at 3.75

The invoice is a sales invoice of 1,000.00 USD plus 16% VAT, approved at rate 3.70: total 1,160.00 USD, `base_total` 4,292.00 ILS. The receipt `RV-2026-00001` is 1,160.00 USD into the USD bank account at rate 3.75, allocated fully to that invoice.

| # | Account | Partner | Currency | Debit | Credit | Rate | Base debit | Base credit |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 1 | Bank USD (the cash account's ledger account) | | USD | 1,160.00 | | 3.75 | 4,350.00 | |
| 2 | `receivables` | Customer B | USD | | 1,160.00 | 3.70 | | 4,292.00 |
| 3 | `fx_gain_loss` | | ILS | | 58.00 | 1 | | 58.00 |
| | **Total** | | | | | | **4,350.00** | **4,350.00** |

The gain is 1,160.00 × (3.75 − 3.70) = 58.00 ILS, a credit. After: the invoice's `paid_amount` 1,160.00 and `status` `paid`; Customer B's lines on `receivables` net to zero in USD (1,160.00 − 1,160.00) and in ILS (4,292.00 − 4,292.00).

---

## 5. Accounting invariants

A command `php artisan books:check` runs these ten checks for every company. It runs after every test that writes to the database (a Pest `afterEach` hook) and every night on production data; a failure fails the test or alerts the owner. Each check is one SQL query that returns the rows that break it, so an empty result is a pass. The checks are built with their tables: 1, 2, 9 and 10 in PK-05; 3 and 7 in PK-06 and extended in PK-07 and PK-08; 4, 5, 6 and 8 in PK-08.

1. **Every booked entry balances in base currency**, has at least two lines, and its totals equal its lines.

```sql
SELECT je.tenant_id, je.id
FROM journal_entries je
LEFT JOIN journal_lines jl ON jl.tenant_id = je.tenant_id AND jl.journal_entry_id = je.id
WHERE je.status IN ('posted', 'reversed')
GROUP BY je.tenant_id, je.id, je.total_debit, je.total_credit
HAVING COUNT(jl.id) < 2
    OR COALESCE(SUM(jl.base_debit), 0) <> COALESCE(SUM(jl.base_credit), 0)
    OR COALESCE(SUM(jl.base_debit), 0) <> je.total_debit
    OR COALESCE(SUM(jl.base_credit), 0) <> je.total_credit;
```

2. **The trial balance balances**, for the company and for each fiscal year.

```sql
SELECT je.tenant_id, je.fiscal_year_id
FROM journal_lines jl
JOIN journal_entries je ON je.tenant_id = jl.tenant_id AND je.id = jl.journal_entry_id
WHERE je.status IN ('posted', 'reversed')
GROUP BY je.tenant_id, je.fiscal_year_id WITH ROLLUP
HAVING SUM(jl.base_debit) <> SUM(jl.base_credit);
```

3. **Each partner's balance on its control account equals what its documents say it owes**, per currency. For receivables: sales invoices − sales returns − receipt vouchers + bounced cheques. For payables, the mirror: purchase invoices − purchase returns − payment vouchers + returned cheques. Manual and opening lines (entries with no source) are left out of both sides; reversed voucher pairs cancel on both sides.

```sql
SELECT tenant_id, partner_id, currency_id, SUM(amt) AS difference FROM (
  SELECT jl.tenant_id, jl.partner_id, jl.currency_id, jl.debit - jl.credit AS amt
  FROM journal_lines jl
  JOIN journal_entries je ON je.tenant_id = jl.tenant_id AND je.id = jl.journal_entry_id
  JOIN partners p ON p.tenant_id = jl.tenant_id AND p.id = jl.partner_id
  WHERE je.status IN ('posted', 'reversed') AND je.source_type IS NOT NULL
    AND jl.account_id = p.receivable_account_id
  UNION ALL SELECT tenant_id, partner_id, currency_id, -total FROM invoices
    WHERE type = 'sales' AND status <> 'draft'
  UNION ALL SELECT tenant_id, partner_id, currency_id, total FROM invoices
    WHERE type = 'sales_return' AND status <> 'draft'
  UNION ALL SELECT tenant_id, partner_id, currency_id, amount FROM vouchers
    WHERE type = 'receipt' AND status = 'posted' AND reversal_of_id IS NULL AND partner_id IS NOT NULL
  UNION ALL SELECT tenant_id, partner_id, currency_id, -amount FROM cheques
    WHERE direction = 'incoming' AND status = 'bounced'
) x
GROUP BY tenant_id, partner_id, currency_id
HAVING SUM(amt) <> 0;
-- The payables query is the same with payable_account_id, credit - debit, 'purchase',
-- 'purchase_return', 'payment', and direction = 'outgoing' AND status = 'returned'.
```

4. **The balance of `notes_receivable` equals the incoming cheques in hand**, per currency.

```sql
SELECT tenant_id, currency_id, SUM(amt) AS difference FROM (
  SELECT jl.tenant_id, jl.currency_id, jl.debit - jl.credit AS amt
  FROM journal_lines jl
  JOIN journal_entries je ON je.tenant_id = jl.tenant_id AND je.id = jl.journal_entry_id
  JOIN accounts a ON a.tenant_id = jl.tenant_id AND a.id = jl.account_id
  WHERE je.status IN ('posted', 'reversed') AND a.system_key = 'notes_receivable'
  UNION ALL SELECT tenant_id, currency_id, -amount FROM cheques
    WHERE direction = 'incoming' AND status = 'in_hand'
) x
GROUP BY tenant_id, currency_id
HAVING SUM(amt) <> 0;
```

5. **The balance of `cheques_under_collection` equals the incoming cheques deposited**, per currency: query 4 with `system_key = 'cheques_under_collection'` and `status = 'deposited'`.

6. **The balance of `notes_payable` equals the outgoing cheques issued**, per currency: query 4 with `system_key = 'notes_payable'`, `credit - debit`, `direction = 'outgoing'` and `status = 'issued'`.

7. **Each cash account's balance equals its ledger account's balance**: the movement its vouchers and cheque events give equals the lines those documents put on its ledger account, and a cash box's ledger balance is not below zero at the end of any day.

```sql
SELECT tenant_id, cash_account_id, SUM(amt) AS difference FROM (
  SELECT ca.tenant_id, ca.id AS cash_account_id, jl.debit - jl.credit AS amt
  FROM cash_accounts ca
  JOIN journal_lines jl ON jl.tenant_id = ca.tenant_id AND jl.account_id = ca.account_id
  JOIN journal_entries je ON je.tenant_id = jl.tenant_id AND je.id = jl.journal_entry_id
  WHERE je.status IN ('posted', 'reversed') AND je.source_type IN ('vouchers', 'cheque_events')
  UNION ALL SELECT tenant_id, cash_account_id, IF(type = 'receipt', -amount, amount) FROM vouchers
    WHERE status = 'posted' AND reversal_of_id IS NULL AND cash_account_id IS NOT NULL
  UNION ALL SELECT ce.tenant_id, ce.cash_account_id, IF(ce.event = 'collected', -c.amount, c.amount)
    FROM cheque_events ce JOIN cheques c ON c.tenant_id = ce.tenant_id AND c.id = ce.cheque_id
    WHERE ce.event IN ('collected', 'cleared')
) x
GROUP BY tenant_id, cash_account_id
HAVING SUM(amt) <> 0;
-- and: cash boxes below zero at the end of any day
SELECT DISTINCT tenant_id, id FROM (
  SELECT ca.tenant_id, ca.id,
         SUM(SUM(jl.debit - jl.credit)) OVER (PARTITION BY ca.tenant_id, ca.id ORDER BY je.entry_date) AS running
  FROM cash_accounts ca
  JOIN journal_lines jl ON jl.tenant_id = ca.tenant_id AND jl.account_id = ca.account_id
  JOIN journal_entries je ON je.tenant_id = jl.tenant_id AND je.id = jl.journal_entry_id
  WHERE ca.type = 'cash' AND je.status IN ('posted', 'reversed')
  GROUP BY ca.tenant_id, ca.id, je.entry_date
) r
WHERE running < 0;
```

8. **Every approved invoice and every posted voucher has exactly one booked entry, and `paid_amount` equals its live allocations.**

```sql
SELECT i.tenant_id, i.id FROM invoices i
LEFT JOIN journal_entries je ON je.tenant_id = i.tenant_id
  AND je.source_type = 'invoices' AND je.source_id = i.id AND je.status IN ('posted', 'reversed')
WHERE i.status <> 'draft'
GROUP BY i.tenant_id, i.id, i.journal_entry_id, i.paid_amount
HAVING COUNT(je.id) <> 1 OR NOT (MAX(je.id) <=> i.journal_entry_id)
    OR i.paid_amount <> (SELECT COALESCE(SUM(va.amount - va.released_amount), 0)
                         FROM voucher_allocations va
                         JOIN vouchers v ON v.tenant_id = va.tenant_id AND v.id = va.voucher_id
                         WHERE va.tenant_id = i.tenant_id AND va.invoice_id = i.id AND v.status <> 'draft');
-- The voucher query is the same on vouchers with status <> 'draft' (originals and reversing
-- vouchers alike): exactly one booked entry has the voucher as its source, and it is
-- vouchers.journal_entry_id. A voucher has no paid_amount, so that part is left out.
```

9. **Numbers of each document type and fiscal year run 1 … n with no gap**: the count and the highest number both equal `next_number − 1`, and the unique keys rule out repeats.

```sql
-- A number's head is all before its last '-' (JV-2026, or JV-2025/2026), matched to prefix-series
-- exactly, so a series is never counted in another whose name starts with it (2026 and 2026-B)
-- and a series named with % or _ means itself; the numbers are counted per head first.
SELECT ds.tenant_id, ds.document_type, ds.series
FROM document_sequences ds
LEFT JOIN (
  SELECT tenant_id, LEFT(number, CHAR_LENGTH(number) - CHAR_LENGTH(SUBSTRING_INDEX(number, '-', -1)) - 1) AS head,
         COUNT(*) AS taken, MAX(CAST(SUBSTRING_INDEX(number, '-', -1) AS UNSIGNED)) AS highest
  FROM (
    SELECT tenant_id, number FROM journal_entries WHERE number IS NOT NULL
    UNION ALL SELECT tenant_id, number FROM invoices WHERE number IS NOT NULL
    UNION ALL SELECT tenant_id, number FROM vouchers WHERE number IS NOT NULL
  ) numbers
  GROUP BY tenant_id, head
) n ON n.tenant_id = ds.tenant_id AND n.head = CONCAT(ds.prefix, '-', ds.series)
WHERE COALESCE(n.taken, 0) <> ds.next_number - 1
   OR COALESCE(n.highest, 0) <> ds.next_number - 1;
```

10. **No booked line is on a group account, outside its period's dates, or in a locked period after the lock time** (the closing entry excepted, R-03).

```sql
SELECT je.tenant_id, je.id
FROM journal_entries je
JOIN journal_lines jl ON jl.tenant_id = je.tenant_id AND jl.journal_entry_id = je.id
JOIN accounts a ON a.tenant_id = jl.tenant_id AND a.id = jl.account_id
JOIN periods p ON p.tenant_id = je.tenant_id AND p.id = je.period_id
WHERE je.status IN ('posted', 'reversed')
  AND (a.is_group = 1
       OR je.entry_date NOT BETWEEN p.start_date AND p.end_date
       OR (p.status = 'locked' AND je.posted_at > p.locked_at AND je.type <> 'closing'));
```

---

## 6. Error codes

Every `code` the API returns with 409, 422 or 423, the rule behind it, and the Arabic message shown at the top of the form (`409`, `423`) or beside the field (`422`). The messages live in `backend/lang/ar` (conventions C1); the accountant reviews the wording in week 7.

| Code | Status | Rule | Arabic message |
| --- | --- | --- | --- |
| `entry_unbalanced` | 422 | R-01 | القيد غير متوازن: مجموع المدين لا يساوي مجموع الدائن |
| `entry_too_few_lines` | 422 | R-01 | القيد يحتاج سطرين على الأقل |
| `entry_not_draft` | 409 | R-02, R-06 | لا يمكن تعديل قيد مرحَّل أو حذفه، ويمكن عكسه بقيد جديد |
| `period_locked` | 409 | R-03, V-16 | الفترة مقفلة ولا تقبل أي حركة بهذا التاريخ |
| `account_not_postable` | 422 | R-05, V-13 | لا يمكن الترحيل إلى هذا الحساب: يجب أن يكون حساباً فرعياً نشطاً |
| `number_taken` | 409 | R-07 | رقم المستند مستخدم، أعد المحاولة |
| `invalid_amount` | 422 | R-09 | المبلغ غير صالح: أرقام فقط وبحد أقصى أربع خانات عشرية، ولا أكثر من خانات عملته |
| `has_history` | 409 | R-12 | لا يمكن الحذف لأن لهذا السجل حركات، ويمكن تعطيله |
| `account_code_taken` | 422 | V-01 | رمز الحساب مستخدم في شجرة الحسابات |
| `invalid_parent` | 422 | V-02 | الحساب الأب يجب أن يكون حساباً رئيسياً من النوع نفسه |
| `account_has_postings` | 409 | V-03 | للحساب حركات مرحَّلة، فلا يمكن تغيير نوعه أو عملته أو جعله رئيسياً |
| `account_currency_not_allowed` | 422 | V-03 | تحديد العملة متاح لحسابات الأصول والخصوم فقط |
| `account_inactive` | 422 | V-04 | الحساب معطَّل ولا يقبل حركات جديدة |
| `fiscal_year_overlap` | 422 | V-05 | السنة المالية تتداخل مع سنة موجودة |
| `fiscal_year_before_closed` | 422 | V-05 | لا تبدأ سنة مالية جديدة قبل نهاية سنة مُقفلة |
| `fiscal_year_invalid_range` | 422 | V-05 | السنة المالية تبدأ أول الشهر وتنتهي آخره ولا تزيد على 12 شهراً |
| `period_lock_order` | 409 | V-06 | تُقفل الفترات بالترتيب، ولا يُفتح إلا آخر فترة مقفلة |
| `year_close_blocked` | 409 | V-07 | لا يمكن إقفال السنة: يجب إقفال كل فتراتها وتوازن ميزان المراجعة، وإقفال السنوات التي قبلها |
| `rate_invalid` | 422 | V-08 | سعر الصرف يجب أن يكون أكبر من صفر، ولا يُدخل سعر لعملة الأساس |
| `rate_date_taken` | 422 | V-08 | يوجد سعر لهذه العملة في هذا التاريخ |
| `base_currency_locked` | 409 | V-09 | لا يمكن تغيير عملة الأساس بعد تسجيل أول قيد |
| `line_amount_invalid` | 422 | V-10 | السطر يحتاج مبلغاً مديناً أو دائناً أكبر من صفر، لا الاثنين معاً |
| `date_outside_fiscal_year` | 422 | V-12 | التاريخ خارج أي سنة مالية |
| `year_closed` | 409 | V-12 | السنة المالية مقفلة ولا تقبل حركات |
| `cost_center_not_postable` | 422 | V-13 | مركز التكلفة يجب أن يكون فرعياً ونشطاً |
| `account_reserved` | 422 | V-13 | هذا الحساب تحركه السندات والشيكات فقط |
| `line_currency_mismatch` | 422 | V-14 | عملة السطر لا تطابق عملة الحساب |
| `rate_required` | 422 | V-14 | أدخل سعر الصرف للعملة الأجنبية |
| `partner_required` | 422 | V-15 | هذا حساب ذمم، فاختر العميل أو المورد |
| `partner_account_mismatch` | 422 | V-15 | الحساب ليس حساب الذمم المحدد لهذا العميل أو المورد |
| `already_reversed` | 409 | V-16 | تم عكس هذا المستند من قبل |
| `reverse_through_document` | 409 | V-16 | هذا القيد أنشأه مستند، فاعكسه من المستند نفسه |
| `partner_code_taken` | 422 | V-17 | رمز العميل أو المورد مستخدم |
| `partner_kind_required` | 422 | V-17 | حدد هل هو عميل أو مورد أو الاثنان |
| `partner_has_postings` | 409 | V-17 | لا يمكن تغيير حساب الذمم بعد وجود حركات |
| `tax_rate_invalid` | 422 | V-18 | نسبة الضريبة بين 0 و100 |
| `tax_account_invalid` | 422 | V-18 | حساب الضريبة يجب أن يكون حساباً فرعياً نشطاً من النوع الصحيح |
| `cash_ledger_invalid` | 422 | V-19 | حساب الصندوق أو البنك يجب أن يكون حساب أصول فرعياً بعملته نفسها |
| `cash_ledger_taken` | 422 | V-19 | هذا الحساب مربوط بصندوق أو بنك آخر |
| `invoice_lines_invalid` | 422 | V-20 | راجع سطور الفاتورة: الكمية أكبر من صفر، والسعر صفر أو أكثر، والخصم لا يتجاوز قيمة السطر |
| `partner_kind_mismatch` | 422 | V-21, V-27 | الطرف يجب أن يكون عميلاً نشطاً للمبيعات والقبض، ومورداً نشطاً للمشتريات والصرف |
| `due_date_before_invoice` | 422 | V-22 | تاريخ الاستحقاق قبل تاريخ الفاتورة |
| `document_not_draft` | 409 | V-24 | لا يُعدَّل إلا المسودة؛ الفاتورة المعتمدة تُصحَّح بمرتجع والسند المرحَّل بسند عكسي |
| `return_source_invalid` | 422 | V-25 | المرتجع يجب أن يكون من فاتورة معتمدة للطرف والعملة نفسيهما |
| `return_quantity_exceeded` | 422 | V-25 | الكمية المرتجعة أكبر من الكمية المتبقية في الفاتورة |
| `supplier_reference_taken` | 422 | V-26 | رقم فاتورة المورد مُدخل من قبل لهذا المورد |
| `voucher_amount_invalid` | 422 | V-27 | مبلغ السند يجب أن يكون أكبر من صفر |
| `allocation_exceeds_voucher` | 422 | V-27 | مجموع التخصيص أكبر من مبلغ السند |
| `allocation_exceeds_balance` | 422 | V-28 | المبلغ المخصص أكبر من الرصيد المتبقي للفاتورة |
| `allocation_invoice_invalid` | 422 | V-28 | لا يمكن تخصيص السند لهذه الفاتورة |
| `cash_currency_mismatch` | 422 | V-29 | عملة الصندوق أو البنك لا تطابق عملة السند |
| `cash_box_negative` | 409 | V-29 | رصيد الصندوق لا يكفي |
| `cheques_total_mismatch` | 422 | V-30 | مجموع الشيكات لا يساوي مبلغ السند |
| `cheque_transition_invalid` | 409 | V-31 | لا يمكن نقل الشيك إلى هذه الحالة |
| `cheque_event_date_invalid` | 422 | V-31 | التاريخ قبل تاريخ الحركة السابقة للشيك |
| `voucher_has_cheques` | 409 | V-31 | سند الشيكات لا يُعكس؛ استعمل ارتجاع الشيك |
| `email_taken` | 422 | V-32 | البريد الإلكتروني مستخدم |
| `last_owner` | 409 | V-32 | لا يمكن تعطيل المالك أو تغيير دوره |
| `plan_limit_reached` | 409 | V-32 | وصلت إلى الحد المسموح في باقتك |
| `company_read_only` | 423 | V-33 | انتهى الاشتراك أو أُوقف: الشركة للقراءة فقط حتى التجديد |
| `import_invalid` | 422 | V-34 | الملف مرفوض كاملاً، راجع الأخطاء في الصفوف المذكورة |
| `validation_failed` | 422 | SB-04, V-30 | راجع الحقول المظللة |
| `two_factor_invalid` | 422 | SB-05 | رمز التحقق غير صحيح |
| `password_weak` | 422 | SB-07 | كلمة المرور 10 أحرف على الأقل وفيها حروف وأرقام |
| `invalid_credentials` | 422 | SB-07 | البريد أو كلمة المرور غير صحيحة |
| `state_conflict` | 409 | SB-08 | حالة السجل لا تسمح بهذا الإجراء، حدّث الصفحة وأعد المحاولة |
| `file_invalid` | 422 | SB-09 | الملف يجب أن يكون PDF أو صورة JPEG أو PNG بحجم 5 ميغابايت أو أقل |

Codes returned with other statuses, listed so that every code of this file is in one place:

| Code | Status | Rule | Arabic message |
| --- | --- | --- | --- |
| `unauthenticated` | 401 | SB-01 | سجّل الدخول للمتابعة |
| `company_blocked` | 403 | SB-01 | حساب الشركة موقوف، تواصل مع الدعم |
| `two_factor_required` | 403 | SB-07 | شركتك تشترط التحقق بخطوتين، فعّله من «حسابي» للمتابعة |
| `forbidden` | 403 | SB-02 | لا تملك صلاحية لهذا الإجراء |
| `not_found` | 404 | R-08, SB-03 | غير موجود |
| `csrf_mismatch` | 419 | SB-06 | انتهت صلاحية الصفحة، أعد تحميلها |
| `too_many_attempts` | 429 | SB-05 | محاولات كثيرة، حاول بعد قليل |
| `account_locked` | 429 | SB-07 | تم إيقاف الدخول مؤقتاً بعد محاولات فاشلة، حاول بعد 15 دقيقة |

---

## 7. Points for the accountant and the owner

The same points are in the [Arabic summary](ar/rules.md). The brief settled the first five; the rest are the safest readings this file took where the plan was silent. Each can be changed before the package that builds it starts.

**For the accountant (signed in week 7)**

1. The automatic entries of section 4.
2. Returns post to the original lines' accounts, not to a separate returns account, at the original invoice's exchange rate, with a share of the line discount.
3. Exchange differences are booked only when a voucher is allocated (and undone when its cheque bounces or is returned); open balances are not revalued at period end in version 1.
4. A cash box cannot go below zero, on any date; a bank account can.
5. The year-close entry is posted into the locked last period of the year, the one exception to "a locked period accepts nothing" (R-03). A closed year does not reopen in version 1.
6. Because the year close runs in base currency, only asset and liability accounts may be limited to one currency (V-03).
7. Manual and opening entries cannot touch the three cheque accounts, so their balances always equal the cheques on hand (V-13, V-34).

**For the owner**

8. Data entry may approve invoices and post vouchers (conventions C5), because those documents build their own entries; it never touches manual entries or periods.
9. Opening balances: the brief's event table says the balancing side is `opening_balances`, and V-34 says the file must balance. This file keeps V-34: the file must balance, and the service adds no line of its own; `opening_balances` is a row the user may put in the file.
10. A voucher paid by cheque is never reversed; it is undone through its cheques. An incoming cheque still in hand that the customer takes back has no path in version 1, and a bounced cheque cannot be deposited again; both need a new receipt or a manual entry.
11. When a cheque bounces, the money is released first from the part of the voucher not allocated, then from the last allocated invoice back.
12. A voucher's part not allocated to an invoice stays unallocated: allocating it later, and refunding a customer's credit balance, are not in version 1.
13. An invoice with a total of zero cannot be approved (V-20).
14. A draft dated in a locked period cannot be saved (R-03).
15. A partner's control account is fixed once it has postings, and a control-account line must name the partner whose account it is (V-15, V-17).
16. The plan's branch limit is checked with the user limit under V-32 (`plan_limit_reached`), because the brief has no rule of its own for branches.
17. Default limits, to confirm: sign-in 5 tries a minute, lockout 15 minutes after 5 failures, passwords at least 10 characters with letters and numbers, uploads up to 5 MB and 10 files per document, export 5 a day per company.

# Look-ahead: open questions of PK-05 to PK-12

Base: `claude/epic-goodall-vxb26a` at `30c6c74`. Report only: no plan or code file was changed. These are the questions the plan files leave open, or answer in two ways, for the build steps still to come. Each would otherwise be met in the middle of a build step and taken as a numbered decision under the delegation, as decisions 45 to 88 were. Nothing here repeats a point those decisions already settle.

How it was done: four read-only reviewers read PK-05/PK-06, PK-07/PK-08, PK-09/PK-10 and PK-11/PK-12 against `docs/conventions.md`, `rules.md`, `database.md`, `tests.md`, the screens S2 to S5, `decisions.md`, `docs/progress.md` and the code built in PK-00 to PK-04. A sample of every reviewer's line references was checked again by hand: `BaseCurrencyLock::locked()` against `isLocked()` in `PK-05.md:59`, the 14 audit events of `database.md:261`, `vouchers.post` against `vouchers.reverse` in `PK-08.md:132`, the two returns texts at `S3.md:1014` and `:1026`, the flat `sales_total` at `scenario.json:1361`, «مستردة» at `S4.md:590` against «رصيد لصالح الشركة» at `PK-09.md:185`, 5 against 10 seconds at `S5.md:225` and `PK-11.md:131`. Line numbers are those of `30c6c74`.

**Who** says who should answer:

- **OWNER**: a business, legal, money, tax or Palestinian accounting-practice point, or one the certified accountant should confirm. A session can take the safe default given, but it should not settle the point alone.
- **SESSION**: a build session can safely take the recommended answer. The best place is the package's `P1-01` step (it already "confirms the contract against the code"), as a plan change before any code.

Within each part the questions are ranked by the earliest step they block. The cross-cutting part comes first because it blocks the earliest steps.

## Cross-cutting

### Q-X-01 Every package's first step waits for the last package's gates and tag
- Blocks: `PK-05-P1-01` (needs `PK-04-P8-01`, `PK-05.md:96`), and in turn `PK-06-P1-01` … `PK-12-P1-01`.
- Disagree: decisions 63 and 79 (`decisions.md:83`, `:99`) let PK-03 and PK-04 start before the gates of the package before, one decision each. Decision 2 (`decisions.md:10`) keeps every gate on the real staging server, which does not exist. `PK-04-P8-01` also needs the accountant's chart review (`PK-04-P6-03`) and a tag a cloud session cannot push (Q-X-02).
- Options: (a) a standing rule: each package starts on the package before it built through its last P6 step that needs no outside person; its P7 and P8 queue for the server, the accountant and the tag, and run in order (from `PK-02-P7-01`) once they exist; (b) one decision per package, as now; (c) stop until the server exists.
- Recommended: (a), written once in `decisions.md`, with each `P1-01` "Needs" line changed to match. Keep the rule from decisions 63 and 79: if a later package changes code an earlier gate covers, the gate runs on the code of that time.
- Who: OWNER (or the managing session under the delegation, as for decisions 63 and 79).

### Q-X-02 No cloud session can push a tag
- Blocks: every `P8-01` (`pk-05` … `pk-12`, `v1.0.0`) and `PK-12-P3-03` (production deploys from a tag `v*`, `PK-12.md:99`).
- Disagree: the seed entry of `docs/progress.md` says the proxy refuses tag pushes and the refs API, and `pk-00` waits for the owner. Each P8 step says "Tags the main branch".
- Options: (a) the owner places each tag by hand, and the next session that sees it ticks the P8 step; (b) P8 is ticked when the record is filled, with the tag as an owner to-do; (c) production deploys from a GitHub release the owner makes in the web page.
- Recommended: (b) for `pk-05` to `pk-11`, so the chain never waits for a tag; (c) for production, which keeps "the owner chooses when production moves" (decision 22).
- Who: OWNER.

### Q-X-03 Audit-log labels and S1-13 links for each new table are in no step
- Blocks: `PK-05-P3-05` and `P3-08` (journal entries, cost centers), `PK-06-P3-02`, `P3-03`, `P3-05` (taxes, partners, cash accounts), `PK-07-P2-01`, `P2-02` (invoices, attachments), `PK-08-P2-01`, `P2-02` (vouchers, cheques), `PK-10-P3-01` (subscriptions).
- Disagree: decisions 73, 77 and 81 say each package adds its tables to `AuditLogQuery::LABELS` and to S1-13's links. `backend/app/Modules/Core/Queries/AuditLogQuery.php:39` stops at `accounts`, and no step of PK-05 to PK-10 lists that file. A draft entry has no `number` (`database.md`, `journal_entries`), so a label by number is empty for a draft.
- Recommended: the step that builds a table's service adds its label and link, with a test that its audit row shows a label: journal entry `number` or «مسودة #id»; cost center, partner, tax `code — name`; cash account `name`; invoice, return, voucher `number` or «مسودة #id»; cheque `cheque_number`; attachment `original_name`; subscription plan code and status, no link. Write it once as a convention (C-section of `conventions.md`) so later packages do not need a decision each.
- Who: SESSION.

### Q-X-04 Audit event names the database does not allow
- Blocks: `PK-06-P2-01` (first audited model of PK-06), `PK-08-P2-02`, `PK-08-P3-07`.
- Disagree: `database.md:261` allows 14 values of `audit_logs.event`, and `backend/app/Modules/Core/Http/Requests/ListAuditLogsRequest.php:21` repeats them for S1-13's filter. `PK-06.md:64` writes `activated` and `deactivated`; `PK-08.md:55` and `:65` write `deposited`, `collected`, `bounced`, `cleared`, `returned`.
- Options: (a) `updated` with `is_active` in the values for a switch (as PK-03 and PK-04 do), and the five cheque events added to `database.md`, the request's list and S1-13's Arabic names, in a plan commit first; (b) every one written as `updated`.
- Recommended: (a). A cheque's life is what the accountant reads the log for; a switch is not.
- Who: SESSION.

### Q-X-05 One lock order for everything that posts
- Blocks: `PK-05-P3-03`; then `PK-06-P3-07` (cash boxes), `PK-10-P3-01`/`P3-03` (plan limits).
- Disagree: `PK-05.md:53` has posting lock the period, then the sequence. `PeriodLockService`, `FiscalYearService::delete` and the year close lock year → periods → sequences (`docs/progress.md`, PK-04-P3-07 and P3-08 entries, which already flag it). Posting never locks the year, yet `year_closed` is one of its refusals, so a close and a post can interleave. PK-06-P3-07 adds cash-account locks with no place in the order. `PlanLimits` (`PK-10.md:50`) and `recordPaidPeriod` (`:46`) lock different rows, so the race P6-02 tests can let both through.
- Recommended: one order written into conventions and `PK-05.md:53`: the company's `tenants` row when the action changes company-wide state (decision 83's pattern; plan limits and paid periods both take it), then fiscal year (shared lock for a post, `FOR UPDATE` for a close), period, cash accounts by id, documents by id, sequence.
- Who: SESSION.

### Q-X-06 The viewer and data entry cannot read periods, but four screens need "هذه الفترة"
- Blocks: `PK-05-P4-06` (S2-09, `S2.md:712`), `PK-09-P4-02`, `P4-04`, `P4-08` (`S4.md:91`, `:308`, `:589`). The backend fix belongs to `PK-05-P3-10`.
- Disagree: `GET /api/v1/periods` is `periods.manage` only (`S2.md:334`; `PeriodPolicy::viewAny`), which the viewer, data entry and the accountant's `reports.view` path do not hold. Cost centers (`S2.md:675`) and taxes (`S3.md:294`) were opened to `reports.view` for the same reason.
- Options: (a) `PeriodPolicy::viewAny` also allows `reports.view`, read only; (b) every report answers `meta.current_period` {`start`, `end`}; (c) the screen uses the calendar month (a calculation in the screen, refused by the rules of the code).
- Recommended: (a), the same as cost centers and taxes, decided once in `PK-05-P1-01` for all five screens.
- Who: SESSION.

### Q-X-07 The accountant's signed entries are the test source of PK-07 and PK-08
- Blocks: `PK-07-P6-01`, `PK-08-P6-01`.
- Disagree: both test "each entry … as the accountant signed it in `docs/reviews/PK-05-entries.md`" (`PK-07.md:233`, `PK-08.md:269`). That file is written by `PK-05-P6-07`, which waits for the accountant (week 7). Under Q-X-01 (a) these steps can come first.
- Recommended: test against `rules.md` section 4 as it stands, and name the accountant's file as the place that overrides it; a later answer of the accountant changes the rule first and the tests with it. Also, the plan writes reviews under `docs/reviews/`; reports like this one live in `docs/review/`. Keep `docs/reviews/` for signed reviews, as the plan says, and create it in `PK-04-P6-03`.
- Who: SESSION.

### Q-X-08 Route files and the router are missing from the steps' file lists
- Blocks: `PK-09-P3-01`, `PK-10-P3-05` to `P3-08`, every screen step.
- Disagree: `backend/routes/api.php` (which must `require` each new module's `routes.php`), `Modules/Platform/routes.php` after `PK-10-P3-04` (`PK-10.md:122`), `Modules/Reports/routes.php` and `frontend/src/app/router.tsx` are in no `Files:` line, while every new screen and route needs them.
- Recommended: each package's `P1-01` adds them to the steps that need them. A session may write a file the step does not list when the step cannot be done without it, and says so in the record.
- Who: SESSION.

## PK-05 Journal and posting engine

### Q-05-01 `BaseCurrencyLock`'s method names
- Blocks: `PK-05-P1-01`, then `P3-09`.
- Disagree: `PK-05.md:59` names `isLocked()` and `assertOpen()`; `backend/app/Support/BaseCurrencyLock.php:11` has `locked()`, already called by `SettingsService` and `CurrencyService`.
- Recommended: keep `locked()`, add `assertOpen()`, fix the contract.
- Who: SESSION.

### Q-05-02 A line amount with more decimals than its currency
- Blocks: `PK-05-P3-01`, `P3-02`.
- Disagree: `conventions.md:21` rounds a document line to the currency's decimal places; the `Amount` rule and `MoneyInput` take 4 decimals for any currency; `PK-05.md:50` rounds only the base amount; `invalid_amount` (`PK-05.md:28`) has no stated trigger. Example: USD `10.125`.
- Options: (a) refuse with `invalid_amount`; (b) round half up on save; (c) store as sent.
- Recommended: (a): never change a figure silently. `MoneyInput` limits the decimals to the line's currency.
- Who: SESSION.

### Q-05-03 The code for a switched-off account at posting
- Blocks: `PK-05-P3-02`, `P3-03`.
- Disagree: `PK-05.md:28` and example `:75` use `account_inactive`, V-04 (`rules.md:162`) too, and S2-06's post action lists it (`S2.md:490`); the post and reverse error lists (`PK-05.md:33`, `:34`) have only `account_not_postable`.
- Recommended: `account_inactive` at save and at post; add it to `:33`. The same for a switched-off cost center.
- Who: SESSION.

### Q-05-04 Draft lines with a switched-off currency or branch, a bad rate, or too many lines
- Blocks: `PK-05-P3-02`, `P3-05`.
- Disagree: V-10 to V-19 (`rules.md`, about lines 210 to 289) and `PK-05.md:28` give no code for a switched-off currency or branch, for a rate of `0`, below zero or with more than 8 decimals (only `rate_required`), and no maximum number of lines.
- Recommended: `validation_failed` on the field for each (`lines.N.currency_id`, `branch_id`, `lines.N.exchange_rate`), at save and at post; at most 500 lines (decisions 69 and 72 are the precedent for limits).
- Who: SESSION.

### Q-05-05 The preview's rounding line and the `=` key
- Blocks: `PK-05-P3-01`, `P3-05`, then `P4-03`.
- Disagree: `PK-05.md:32` gives `rounding_line` no shape; `S2.md:510` gives {`base_debit`, `base_credit`} or null; neither says whether `difference` and `balanced` are before or after the rounding line, and `S2.md:529` fills a line from `difference`, which is wrong when a rounding line will take it.
- Recommended: `difference` before rounding, `balanced` after; `=` fills only when `rounding_line` is null; the rounding line is last, on `rounding` (`5302`), with the fixed description «فرق تقريب» and no cost center.
- Who: SESSION.

### Q-05-06 What a reversal copies, and switched-off items on it
- Blocks: `PK-05-P3-04`.
- Disagree: `PK-05.md:34` takes `entry_date` and `description` only and lists `account_not_postable` for a reversal; R-02 requires a reversal for every correction; only `partner_required` is exempted for reversals (PK-06 point 11).
- Options: (a) copy every line field with the original rates and swap the sides, skipping the active checks (period and year checks stay); (b) re-rate at the new date; (c) refuse until the item is switched on again.
- Recommended: (a): the reversal cancels exactly, in base currency too. The accountant confirms the active-check exemption in week 7.
- Who: OWNER (accountant), safe default (a).

### Q-05-07 The audit rows of a reversal and a year close
- Blocks: `PK-05-P3-04`, `P3-11`.
- Disagree: `PK-05.md:62` lists events without saying on which record.
- Recommended: `reversed` on the original (values: the reversing entry's id), `posted` on the new entry; `closed` on the year, `posted` on the closing entry.
- Who: SESSION.

### Q-05-08 Cost centers have no read-one route, but two pickers need one
- Blocks: `PK-05-P3-08`, then `P4-05`, `P4-06`.
- Disagree: `PK-05.md:21` to `:25` and `S2.md:675` to `:679` have no `GET /api/v1/cost-centers/{id}`; S2-08's parent `EntityPicker` (`S2.md:648`) on edit and S2-09's cost-center filter read from the address call `{endpoint}/{id}` (the gap decision 88 met for currencies).
- Recommended: add `GET /api/v1/cost-centers/{id}` in `P3-08` with the list's policy.
- Who: SESSION.

### Q-05-09 Closing a year with nothing to close, and closing out of order
- Blocks: `PK-05-P3-11`.
- Disagree: rules 4.17 (`rules.md`, about lines 690 to 698) assumes revenue and expense lines; with all balances zero the closing entry has no line, which `entry_too_few_lines` and R-01 refuse. Nothing says whether an earlier open year blocks closing a later one.
- Recommended: no closing entry when there is nothing to close (`closing_entry` null), the year still closes; an earlier year still open refuses the close with `validation_failed`.
- Who: OWNER for the order rule (accounting practice), SESSION for the empty case.

### Q-05-10 Another company's id in a filter: 422 or an empty list
- Blocks: `PK-05-P3-06`, `P3-10`; also `PK-06-P3-04`.
- Disagree: gate G3 (`PK-05.md:320`, `PK-06.md:273`) expects 422 "from the scoped rule"; PK-04's accounts list answers an empty list (its reading, recorded in `docs/progress.md`).
- Recommended: 422 on the id filters of PK-05 onward, as the gates say; the PK-04 list stays as built and the difference is noted.
- Who: SESSION.

### Q-05-11 Balances on the account picker, and their side when zero
- Blocks: `PK-05-P3-09`, `P3-10`; also PK-06's `receivable_side`, `payable_side`.
- Disagree: `PK-05.md:40` gives `include=balance` "only with `accounts.view`" but not what others get, and no default date; `S2.md:79` says picker abilities get no balance; `S2.md:733` has only مدين and دائن for the side.
- Recommended: without the ability the balance is left out (no 403); `balance_date` defaults to today in the company's time zone; a zero balance has side null, shown as «—».
- Who: SESSION.

### Q-05-12 The ledger's opening balance under its filters, and group accounts
- Blocks: `PK-05-P3-10`, `P4-06`.
- Disagree: S2-09 (`S2.md:699` to `:786`) gives branch, cost-center and partner filters but not whether the opening balance follows them, nor whether a group account can be chosen.
- Recommended: the opening balance follows the same filters; final accounts only in version 1.
- Who: SESSION.

### Q-05-13 A draft's PDF, and whose draft a user may change
- Blocks: `PK-05-P3-05`, `P3-07`.
- Recommended: a draft prints with the watermark «مسودة»; any holder of `journal.create` edits or deletes any draft of the company (the log keeps who did it).
- Who: SESSION.

### Q-05-14 `PK-05-P4-07` writes files of an unbuilt step
- Blocks: `PK-05-P4-07`.
- Disagree: its Files (`PK-05.md:229`) change `frontend/src/features/fiscal-years/CloseYearDialog.tsx` and `Page.tsx`, created by `PK-04-P4-04`, not ticked yet.
- Recommended: nothing to decide if the order holds; under Q-X-01 the session checks `PK-04-P4-04` is merged first.
- Who: SESSION.

## PK-06 Parties, taxes and cash accounts

### Q-06-01 Seeding `VAT16` for companies that already exist
- Blocks: `PK-06-P2-01`.
- Disagree: `PK-06.md:70` covers registration; the data migration does not say what it does with a company that already set a default tax, or renamed or switched off `2103` or `1105`.
- Recommended: create `VAT16` only where the company has no tax, set a default only where it is null, skip and log a company whose account is missing or switched off.
- Who: SESSION.

### Q-06-02 Partner field limits and a party's switched-off kind
- Blocks: `PK-06-P2-02`, `P3-03`.
- Disagree: `S3.md:188` and `:195` give `address` and `notes` no limit; the code's characters, `credit_limit` of zero or below, and a switched-off currency are unstated. `PK-06.md:23` to `:25` and `:55` do not say what happens to a receivable account or credit limit sent for a supplier-only party, or when the customer kind is switched off later; `ControlAccounts` (`:60`) makes every account a partner names a control account, so a stray 4xxx account would be locked against manual lines.
- Recommended: address 500 and notes 2000 characters (decision 69), the code as an account code, `credit_limit` null or above zero, a switched-off currency refused; a kind that is off has its fields cleared on save, and switching a kind off is refused while booked lines exist on that side.
- Who: SESSION.

### Q-06-03 The account pickers of S3-02 and S3-04
- Blocks: `PK-06-P3-01`, then `P4-02`, `P4-04`.
- Disagree: S3-04's ledger picker (`S3.md:350`) lacks `filter[exclude_control]=1` and `filter[exclude_cash]=1`, which V-19 (`PK-06.md:58`) needs; on edit the box's own account would be hidden.
- Recommended: add both filters, and pass the current account as `selected` on edit.
- Who: SESSION.

### Q-06-04 Deleting or clearing a default tax
- Blocks: `PK-06-P3-02`.
- Disagree: `PK-06.md:53` deletes through `ReferenceGuard`, which cannot see a value inside `tenant_settings` (the gap of decision 64); `:231` expects a delete refused when "a tax setting" names the tax.
- Recommended: refused with `validation_failed` on `is_default`, as decision 64; a default may be cleared to null (no tax proposed); switching off a default is refused on `is_active`.
- Who: SESSION.

### Q-06-05 The shape of `meta.stats`
- Blocks: `PK-06-P3-04`, `P3-05`, then `P4-01`, `P4-04`.
- Disagree: `S3.md:21` makes every figure {`value`, `previous`, `change`}; `PK-06.md:21`, `:33`, `S3.md:131`, `:383` give flat keys.
- Recommended: objects, as `S3.md:21` and the shared `StatsStrip`; figures "as of today" have `previous` and `change` null.
- Who: SESSION.

### Q-06-06 When a cash account is "in use"
- Blocks: `PK-06-P3-05`, then `P4-04`.
- Disagree: `S3.md:357` counts vouchers, cheques and cheque events; `PK-06.md:59` and point 6 (`:365`) also count a booked line on its ledger account, which `ReferenceGuard` cannot see.
- Recommended: the package file's reading; the delete also asks the ledger and answers `has_history`; correct `S3.md:357`.
- Who: SESSION.

### Q-06-07 The code for a switched-off partner on a manual line
- Blocks: `PK-06-P3-06`.
- Disagree: `PK-06.md:51` requires an active partner on a manual entry but names no code; S2-06 (`S2.md:488`, `:490`) lists `partner_required` and `partner_account_mismatch` only.
- Recommended: `validation_failed` on `lines.N.partner_id`; no new code.
- Who: SESSION.

## PK-07 Invoices and returns

### Q-07-01 `reference` on a sales invoice
- Blocks: `PK-07-P2-01`.
- Disagree: `database.md` (`invoices`, about lines 739 to 788) says `reference` is NULL on sales; the contract (`PK-07.md:21` to `:38`) takes it for every type.
- Recommended: refused on sales, as the database says; changing it is a database change first.
- Who: SESSION.

### Q-07-02 Inclusive prices in `invoice_items`
- Blocks: `PK-07-P3-01`.
- Disagree: `database.md` (`invoice_items`, about lines 790 to 824) gives only the exclusive formula; V-23 (`rules.md:316`) gives the inclusive one.
- Recommended: V-23 wins; correct the database note in a plan commit first.
- Who: SESSION.

### Q-07-03 Rounding across several partial returns
- Blocks: `PK-07-P3-01`, `P3-06`.
- Disagree: each return rounds its share of discount, net and tax half up per line (C2, V-23); V-25 (`rules.md:333`) is silent on the sum, so the returns can miss the invoice total by 0.01 and the states of rule 4.15 never reach `cancelled`, or leave 0.01 open.
- Options: (a) the return that brings a line to its full quantity takes the line's remaining discount, net and tax; (b) a tolerance of 0.01; (c) the difference to `rounding`.
- Recommended: (a), exact with no tolerance.
- Who: OWNER (accountant), safe default (a).

### Q-07-04 A return's tax rate, and switched-off items on a return
- Blocks: `PK-07-P3-06`.
- Disagree: `PK-07.md:47` has `approve()` copy `tax_rate` again from the tax, for returns too; `:48` (`ReturnLines`) and V-25 copy the original line's rate. V-21 (`rules.md`, about line 300) refuses switched-off partners and accounts on any invoice, returns not excepted, so a return to a customer switched off since is impossible.
- Recommended: a return keeps the original's rate and skips the active checks for what it copies from the original; only its own new fields are checked. Fix `:47` first.
- Who: OWNER (accountant, credit-note practice), safe default as recommended.

### Q-07-05 Which accounts an invoice line may take
- Blocks: `PK-07-P3-02`.
- Disagree: screens S3 point 3: revenue for sales, expense or asset for purchases; the `exclude_reserved` filter (`AccountTree.php:110` to `:150`) leaves out only the cheque accounts, so `vat_input`, `fx_gain_loss` (`4201`), `rounding` (`5302`) and the cash ledgers can be chosen.
- Recommended: refuse every system account of C7 on an invoice line (`validation_failed`), and add `exclude_cash` and `exclude_control` to the picker.
- Who: OWNER (accountant), safe default as recommended.

### Q-07-06 `line_currency_mismatch` on invoices and vouchers
- Blocks: `PK-07-P3-02`, `PK-08-P3-02`.
- Disagree: V-14 (`rules.md:244` to `:246`, error table `:924`) defines it; it is in no error list of `PK-07.md`, `PK-08.md` or S3. The account picker's `filter[currency_id]` matches one currency exactly, so it cannot list "no currency or this currency".
- Recommended: the services refuse an account limited to another currency with V-14's code, and the filter gains "this currency or none".
- Who: SESSION.

### Q-07-07 Must an invoice name a branch?
- Blocks: `PK-07-P3-02`.
- Disagree: S3-06 shows the branch optional and `invoices.branch_id` is nullable; nothing says whether a company with several branches must choose one.
- Recommended: optional, as written.
- Who: OWNER (confirm only).

### Q-07-08 Attachments: names, download and scanning
- Blocks: `PK-07-P3-07`.
- Disagree: `database.md` (`attachments`, about lines 324 to 347) and SB-09 give the size and type only: no malware scan, no quota per company, `original_name` not cleaned (path or right-to-left override characters), no word on inline or download.
- Recommended: a random stored name, the type checked from the content, the original name cleaned and sent as `Content-Disposition: attachment`; no scan and no quota in version 1, both points for the owner.
- Who: SESSION; OWNER for a scan or a quota.

### Q-07-09 The printed foreign-currency tax invoice and the printed return
- Blocks: `PK-07-P3-05`.
- Disagree: S3-09 prints the totals in the document's currency only, with no VAT in shekels, and prints a return as «مرتجع مبيعات» without tax numbers or the amount in words; decision 41 makes the sales print a «فاتورة ضريبية» with both tax numbers.
- Options: (a) as written; (b) a foreign-currency invoice also prints the VAT and total in shekels at its rate, and a return prints as a tax credit note («إشعار دائن») with both tax numbers and the original invoice's number.
- Recommended: (b), confirmed by the accountant.
- Who: OWNER (accountant, tax practice).

### Q-07-10 An original with nothing left to return
- Blocks: `PK-07-P4-09`.
- Disagree: `S3.md:1014` shows the page message `return_source_invalid`; `S3.md:1026` shows the empty text «أُرجعت كل كميات هذه الفاتورة».
- Recommended: the empty text, with no save; `return_source_invalid` only for a refused approval.
- Who: SESSION.

## PK-08 Vouchers and cheques

### Q-08-01 Which ability reverses a voucher
- Blocks: `PK-08-P1-01`, `P3-03`.
- Disagree: `PK-08.md:132` (`VoucherPolicy`) gives "reverse with `vouchers.post`" and `:13` lists "a reverse ability of its own" as out of the package, against decision 5, the contract (`:30`), `:144`, `:445`, `:467` and screens S3 point 5 (`vouchers.reverse`).
- Recommended: `vouchers.reverse` everywhere (decision 5); fix `:13` and `:132`.
- Who: SESSION.

### Q-08-02 The bank at a cheque's `cleared` event
- Blocks: `PK-08-P3-07`.
- Disagree: V-31 (`rules.md:381`) asks "a bank account for deposited and cleared"; the contract (`PK-08.md:36`) and S3-17 (`/clear` takes `event_date` and `notes`) use the bank fixed at payment.
- Recommended: `/clear` takes no bank; correct V-31 first.
- Who: SESSION.

### Q-08-03 Allocating to an invoice dated after the voucher, or of another branch
- Blocks: `PK-08-P3-02`.
- Disagree: V-27 and V-28 check partner, currency, type and open amount, not dates or branches; S3-19 says a balance is the company's, not a branch's.
- Recommended: refuse an invoice dated after the voucher (`validation_failed`); allow another branch.
- Who: OWNER (accountant).

### Q-08-04 Cheque dates
- Blocks: `PK-08-P3-02`, `P3-07`.
- Disagree: V-30 and V-31 check only the order of the events (`cheque_event_date_invalid`); nothing says whether a due date may be before the voucher, or a post-dated cheque deposited before its due date.
- Recommended: due date on or after the voucher date; a deposit any time after the voucher date (the bank decides).
- Who: OWNER (local cheque practice), safe default as recommended.

### Q-08-05 The same cheque entered twice
- Blocks: `PK-08-P2-02`.
- Disagree: `cheques` (`database.md`, about lines 895 to 927) has no unique key on the number.
- Options: unique keys; a warning only.
- Recommended: unique (`tenant_id`, `cash_account_id`, `cheque_number`) for outgoing cheques from our own bank; a warning only for incoming ones, whose bank name is free text.
- Who: OWNER.

### Q-08-06 The proposed due date of the first cheque
- Blocks: `PK-08-P3-03`.
- Disagree: `PK-08.md:54` proposes "the last cheque's due date plus one month", undefined for the first.
- Recommended: the voucher's date.
- Who: SESSION.

### Q-08-07 A party with lines in several currencies on the statement and the aging
- Blocks: `PK-08-P3-10`, `P3-11`.
- Disagree: S3-18 and S3-19 work one currency at a time (screens S3 point 6); no total over all of a party's currencies exists; S3-19's `unlinked` (`S3.md:1729`) can be either sign.
- Recommended: as written, one currency at a time, with a line on the print saying so.
- Who: OWNER (confirm only).

## PK-09 Reports and dashboard

### Q-09-01 The hand-calculated scenario does not match the report contract
- Blocks: `PK-09-P1-01`, `P6-01`.
- Disagree: (a) `scenario.json:1361` has `"sales_total": "5072.0000"`, while `S4.md:607` gives {`base_taxable_amount`, `base_tax_amount`}; (b) `scenario.json:1275`'s `monthly` has `revenue` and `expenses`, while `PK-09.md:23` gives {`month`, `net_profit`}; (c) `PK-09.md:203` and `tests.md:187` compare the balance sheet "before and after the close", while the scenario only locks January; (d) its opening entry is `type: opening`, which the manual journal API never takes.
- Recommended: change the scenario to the contract with `scripts/scenario.py`; read "close" as the period lock; post the opening entry through `PostingService::postNew` in `Scenario.php` (a service call, allowed by `tests.md` section 7). Drop `P1-01`'s "choose the chart library" (decisions 17 and 18 settled it).
- Who: SESSION.

### Q-09-02 The 200,000-line seeder and the posting rule
- Blocks: `PK-09-P2-01`, `P6-03`.
- Disagree: `PK-09.md:89` to `:90` ask for `ReportsVolumeSeeder`; R-10 and `CLAUDE.md` let only `PostingService` write journal lines, and the architecture test covers only `app/`, so a raw insert in a seeder would pass the test and break the rule.
- Recommended: seed through `PostingService::postNew`, once per CI job, saved as a MySQL dump for the timed runs. No exception to a code rule.
- Who: SESSION (OWNER only if an exception is wanted).

### Q-09-03 How the speed targets are measured
- Blocks: `PK-09-P6-03`.
- Disagree: "within 2 s / 1.5 s on the CI machine" (`PK-09.md:215`) gives no method; a wall-clock test on a shared runner is flaky, and `tests.md:405` treats flaky as failing.
- Recommended: in-process, one warm-up, median of five, the query count asserted strictly; the times recorded, a missed time is a finding, not a failed build.
- Who: SESSION.

### Q-09-04 "Leave out the closing entry", and long PDF exports
- Blocks: `PK-09-P3-02`, `P3-05`.
- Disagree: `PK-09.md:22`, `:40`, `S4.md:306` do not say whether earlier years' closing entries or the opening columns are covered. The account statement exports every line of up to 366 days, while `config/export.php:14` stops a print after 30 seconds.
- Recommended: leave out only closing entries dated inside the range; refuse a PDF of more than 5,000 lines with `validation_failed` asking for a shorter range (Excel stays streamed).
- Who: SESSION.

### Q-09-05 "The previous period" and the change percentage
- Blocks: `PK-09-P3-03`, `P3-07`.
- Disagree: `PK-09.md:41` and `S4.md:364` say "the same length just before", which gives 02/03–31/03 for April, while G5 (`PK-09.md:288`) expects March; 29/02 has no previous year; `S4.md:111` divides by a previous figure that may be negative.
- Recommended: whole months give the same number of whole months before, otherwise the same length; 29/02 maps to 28/02; change % = (value − previous) / |previous| × 100, two decimals, null when previous is zero.
- Who: SESSION.

### Q-09-06 The tax report's ledger check, and the word for a negative net VAT
- Blocks: `PK-09-P3-06`, `P4-08`.
- Disagree: `PK-09.md:44` checks "each tax account"; `S4.md:610` the accounts of the taxes shown, which under `filter[tax_id]` includes the other taxes on the same account. `S4.md:590` says «مستردة»; `PK-09.md:185` «رصيد لصالح الشركة».
- Recommended: the accounts of the taxes shown, summing every tax on them; «رصيد لصالح الشركة», which promises no refund.
- Who: OWNER (accountant) for the word; SESSION for the check.

### Q-09-07 Dashboard figures against the balance sheet
- Blocks: `PK-09-P3-07`, `P6-02`.
- Disagree: cash counts active boxes only (`S4.md:107`); receivables count lines naming a partner (`S4.md:108`), which leaves out partnerless lines (decision 11); the balance sheet has no such totals, yet `PK-09.md:136` and `:209` test that they are equal. Overdue cheques reach neither the count (today to 7 days, `S4.md:123`) nor the list.
- Recommended: define each tie as the sum of the balance-sheet rows of the same accounts (every cash ledger, switched off or not; every partner control account); count cheques due by today + 7, overdue included; every count follows the branch.
- Who: SESSION.

### Q-09-08 The table view of a report is not a `DataTable`
- Blocks: `PK-09-P4-01`, then `P4-04` to `P4-08`.
- Disagree: `S4.md:99` and `PK-09.md:143` say the table view is a `DataTable` of rows passed in; `DataTable` reads only from an endpoint (`source` is required, decision 61), and report rows need section headers, subtotals and indent by level.
- Recommended: `P4-01` builds a `TableView` over the rows given, beside `DataTable`, with sections, subtotals and indent.
- Who: SESSION.

## PK-10 Subscriptions and platform owner

### Q-10-01 Companies with no subscription, and plans on a fresh database
- Blocks: `PK-10-P1-01`, `P2-01`.
- Disagree: only demo companies get a trial (`PK-10.md:94`); plans come only from `PlanSeeder`. Companies registered on staging before PK-10 have no row, which S5-01 assumes cannot happen; registration fails on a database with no plan.
- Recommended: one migration inserts the plans and gives every company without a row a trial from now; a missing registration plan refuses registration with a clear error, never a 500.
- Who: SESSION for the mechanism; OWNER for the plan and trial length existing companies get.

### Q-10-02 Real plans, prices and billing currency
- Blocks: `PK-10-P2-01`; before production.
- Disagree: the plans of `PK-10.md:62` are examples (`basic`: 2 users, 1 branch, 20 USD); `S5.md:545` names "the platform's billing currencies" with no list; `PUT` lets a plan in use change its currency.
- Recommended: `billing_currencies = ['USD']` until the owner says otherwise; a plan's currency locked once a subscription uses it, as its code is.
- Who: OWNER for the values; SESSION for the lock.

### Q-10-03 The exact moment a trial or a paid period ends
- Blocks: `PK-10-P3-01`.
- Disagree: the ends are timestamps; the platform owner enters dates and has no company time zone; "a date not after today" (`PK-10.md:28`) does not say whose today; days left (`S1.md:439`, `S5.md:74`) have no rule for part days.
- Recommended: a date means the end of that day in the company's time zone, stored as the UTC moment of the next local midnight; days left are calendar days there.
- Who: SESSION.

### Q-10-04 Grace and a reminder before the end
- Blocks: `PK-10-P3-01`.
- Disagree: the company turns read-only at the exact end (`PK-10.md:45`); the banner is the only warning.
- Options: as written; a 3-day grace; one email to the owner 3 days before.
- Recommended: as written for version 1 (read-only loses no data); the email if the owner asks.
- Who: OWNER.

### Q-10-05 Platform audit rows against the audit code as built
- Blocks: `PK-10-P3-01`, `P3-06`, `P3-07`, `P6-03`.
- Disagree: the contract writes the platform's actions without a company (`PK-10.md:44`, `:58`; `S5.md:463`), but `AuditLogger::log` takes the company from the record (`backend/app/Support/AuditLogger.php:32` to `:36`) and `Tenant` is `Audited`, so a block, a paid period or an expiry is a company row with `user_id` NULL (decision 66) and S5-06's event list stays empty. That row would carry `subscriptions.notes` into the company's own log, which `S5.md:85` forbids.
- Recommended: keep the company row (the company sees what changed, R-11) without `notes` (`$auditExcept`), and the service writes a second, platform row with the notes.
- Who: SESSION.

### Q-10-06 Checks on a paid period and a trial extension
- Blocks: `PK-10-P3-07`.
- Disagree: `PK-10.md:28` says the extension takes "a date not after today"; `S5.md:469` and `:478` say after today and after the current end. A paid period refuses only an end before its start.
- Recommended: an extension ends after today and after the current end; a paid period's end is after today; its start defaults to the old end while that period runs.
- Who: SESSION.

### Q-10-07 How the trial joins registration
- Blocks: `PK-10-P3-01`.
- Disagree: `config/registration.php` takes classes called with `(Tenant, User)`; `startTrial` is a service method and no class is in the Files (`PK-10.md:104`); a plan may have `trial_days` 0, which makes a new company read-only at once.
- Recommended: add `Platform/Registration/StartTrial.php`; refuse `trial_days` 0 on the registration plan.
- Who: SESSION.

### Q-10-08 What the read-only company may still do, and what the viewer sees
- Blocks: `PK-10-P3-02`, `P6-04`.
- Disagree: `S1.md:440` makes `read_only` true for `expired` or `suspended` only, while `CurrentSubscription::isReadOnly` (`PK-10.md:45`) is also true past the end before the hourly job runs. The banner's «إعادة إرسال رابط التحقق» (`S1.md:385`) calls a route not in the exempt list (`PK-10.md:48`, `rules.md:396`). G4 (`PK-10.md:267`) expects 403 for the viewer, but the middleware answers 423 before any ability check (`:109`).
- Recommended: `/me` uses `isReadOnly`; the verification resend is exempt (account security, already limited); G4 expects 423 for every role.
- Who: SESSION.

### Q-10-09 The renewal request
- Blocks: `PK-10-P3-04`.
- Disagree: it writes no row and "the email is the record" (`S5.md:105`), so a failed mail loses the request; "3 a day" (`PK-10.md:22`) has no window; S5-01 shows no payment instructions.
- Recommended: 3 in a rolling 24 hours per company; a failed mail is logged and kept in `failed_jobs`; `config/platform.php` gains `payment_instructions`, shown on S5-01 once the owner gives them.
- Who: SESSION; OWNER for the bank details.

### Q-10-10 Two-factor for the platform owner
- Blocks: `PK-10-P3-05`.
- Disagree: `S5.md:288` draws F1 as sign-in → two-factor code → dashboard; `EnsureTwoFactor` lets the platform owner through, and PK-03 tests "the platform owner is never asked" (`PK-03.md:165`). This account can block any company.
- Recommended: required; `EnsurePlatformOwner` answers `two_factor_required` until it is confirmed, except on the own two-factor routes; change the PK-03 test.
- Who: OWNER.

### Q-10-11 The `platform:owner` command, and the monthly revenue
- Blocks: `PK-10-P3-05`.
- Disagree: "creates or resets the one platform owner" (`PK-10.md:55`) does not say what a second email does, and the owner's row is inserted directly, so no audit row; "yearly ÷ 12" (`:53`) does not say whether each row or the sum is rounded, and the counts use the stored status, an hour late.
- Recommended: a second email is refused without `--replace`; the command writes a platform audit row; per currency, sum then divide by 12 once, then round; count by `isReadOnly`'s rule.
- Who: SESSION.

### Q-10-12 Two visual pieces no step builds
- Blocks: `PK-10-P4-01`, `P4-02`.
- Disagree: S5-01 and S5-06 use a usage meter list (`S5.md:61`), S5-04 a tall segmented bar (`S5.md:297`); neither is among the six widgets, and no Files line names them.
- Recommended: `UsageMeter.tsx` in `P4-01`, `SegmentedBar.tsx` in `P4-02`, under `src/components/shared/widgets/`, plan first.
- Who: SESSION.

## PK-11 Data import and export

### Q-11-01 Cheques on hand on the day a company moves in
- Blocks: `PK-11-P1-01`; `PK-12-P6-02`.
- Disagree: V-34 refuses the three cheque accounts in the opening file (`rules.md:404`, `PK-11.md:38`), and their balance always equals the cheques on hand (`rules.md:993`); nothing says how a company's post-dated cheques come in, everyday practice in Palestine.
- Options: (a) import the party's balance without them, then one receipt or payment voucher by cheque per cheque, dated the year's first day, written into S5-02's hint and the guide; (b) a cheques sheet in the template (new scope, touches invariants 4 to 6); (c) a holding account by hand.
- Recommended: (a), no new code, confirmed by the accountant.
- Who: OWNER (accountant).

### Q-11-02 A company that moves in during the year
- Blocks: `PK-11-P1-01`; `PK-12-P6-02`.
- Disagree: the opening entry is dated the year's first day (`rules.md:708`, `PK-11.md:39`); nothing says whether revenue and expense accounts may appear in the file.
- Options: (a) year-start balances and the months already passed entered as documents; (b) a trial balance at the move-in date, revenue and expense to date as opening rows; (c) a short first fiscal year from the move-in month.
- Recommended: allow revenue and expense rows, and let the accountant choose (a) or (b) per company; the guide shows both.
- Who: OWNER (accountant).

### Q-11-03 Importing into a year that has booked years before it
- Blocks: `PK-11-P3-02`.
- Disagree: the validator refuses only a live opening entry and a locked or closed year (`PK-11.md:38`); opening balances count every booked line before the range (`S4.md:285`), so importing into 2027 when 2026 is booked doubles every balance-sheet account.
- Recommended: refuse on `fiscal_year_id` when any booked entry is dated before the year; change V-34 first.
- Who: SESSION (accountant to confirm).

### Q-11-04 Correcting an import once January is booked or locked
- Blocks: `PK-11-P1-01`, `P4-01`.
- Disagree: "reverse, then import again" (`PK-11.md:28`, `:58`), but a reversal takes any date on or after the entry (`PK-05.md:34`), so a reversal dated March leaves January and February holding both openings; a locked January refuses the new import.
- Recommended: the reversal of an `opening` entry is dated the entry's own date; S5-02 says a locked January is unlocked first (V-06).
- Who: SESSION.

### Q-11-05 Reading the Excel file
- Blocks: `PK-11-P1-01`, `P3-01`, `P3-02`.
- Disagree: the reader takes a number cell "as it is" (`PK-11.md:37`, `:57`), but Excel stores many typed values as `4.1500000000000004`, which R-09 refuses; Arabic-Indic digits, formula cells and a moved sheet are not covered; the reader refuses a differing header, but the seven Arabic headers are written nowhere (`S5.md:157` has one label for two columns); SB-09 and `file_invalid` (`rules.md:488` to `:492`, `:964`) cover PDF and images up to 5 MB, not `.xlsx` up to 2 MB (`PK-11.md:23`); the validator does not check a cash box going below zero (V-29), so the preview passes and the import fails with 409.
- Recommended: round number cells to 15 significant digits with bcmath; Western digits; a formula cell is a row error; the sheet found by its name «الأرصدة»; the seven headers written into PK-11 and S5-02; SB-09 extended to the import file; `cash_box_negative` checked as a row error.
- Who: SESSION.

### Q-11-06 Small contradictions of S5-02 and S5-03
- Blocks: `PK-11-P2-01`, `P4-01`, `P4-02`.
- Disagree: «تنزيل الأخطاء» (`S5.md:179`, `:194`) has no endpoint and no step; polling every 5 seconds (`S5.md:225`) or 10 (`PK-11.md:131`); the export leaves out the company's own `tenants` row (no `tenant_id`, `database.md:84` to `:104`), so its name and tax number are missing.
- Recommended: errors as a UTF-8 CSV built in the browser from the preview answer; 5 seconds (the screen file owns the screen); `company.csv` from the company's own row.
- Who: SESSION.

### Q-11-07 Export files outliving their 7 days
- Blocks: `PK-11-P3-05`; `PK-12-P3-05`.
- Disagree: export records live in Redis, which the stack keeps only in memory (`deploy/compose/docker-compose.yml:93`); lost keys leave ZIPs the prune never finds (`PK-11.md:42`); the backup copies the private storage (`PK-12.md:26`), so each ZIP, a full copy of a company's data, is kept a year against "7 days" (screens S5 point 12).
- Recommended: prune by file age too; leave `exports/` out of the backup; Redis persistence and a password in `provision.sh`.
- Who: SESSION.

## PK-12 Production launch

### Q-12-01 The staging server's description lacks what the gates need
- Blocks: `PK-04-P6-03` (the chart exported from staging, `PK-04.md:279`) and every gate on staging.
- Disagree: `deploy/staging/README.md:14` to `:20` has no Chromium (decisions 80 and 84), no scheduler (the nightly `books:check`, the hourly expiry of PK-10, the prune of PK-11), and runs the queue with systemd where `PK-12.md:105` uses Supervisor.
- Recommended: a small fix-up of the README before the first staging gate: Chromium in its sandbox as `www-data`, the scheduler, one process manager for both servers.
- Who: SESSION.

### Q-12-02 Product name and domain
- Blocks: `PK-12-P1-01`, `P3-01`, `P4-01`; the mail sender and staging's host name sooner.
- Disagree: postponed (`accounting-saas.md:204`); the temporary name differs («المحاسب» in the frontend, `Accounting SaaS` in `backend/.env.example`).
- Recommended: decide before PK-12; serve the app on `app.<domain>` so the bare domain stays free for a website, minding HSTS `includeSubDomains` (`deploy/staging/nginx.conf:26`).
- Who: OWNER.

### Q-12-03 Hosting provider and where the data lives
- Blocks: `PK-12-P1-01` and later; staging now.
- Disagree: decision 2 chooses no provider.
- Options: an EU VPS (Germany, Finland); a Gulf cloud region; a Jordanian or local host.
- Recommended: an EU VPS provider with hourly billing and an API (for the restore drills), Ubuntu 24.04, with the lawyer's view on where data may be kept; the privacy policy names the country.
- Who: OWNER.

### Q-12-04 Mail, error monitor and alerts
- Blocks: `PK-12-P1-01`, `P3-04`, `P3-07`, `P3-08`, `P4-02`.
- Disagree: SPF, DKIM and DMARC are nowhere in `docs/`; the support address must receive mail, the provider only sends. The monitor must take no body or amount (`PK-12.md:29`) and offer cron checks for the scheduler heartbeat (`:105`); the browser's errors are blocked by the policy (no `connect-src`, `deploy/staging/nginx.conf:25`); the alert goes to "the platform owner's email" (`PK-12.md:28`), while the contact address is in `config/platform.php`.
- Recommended: a transactional mail service with SPF, DKIM and DMARC, and a separate support inbox; a Sentry-protocol monitor (Sentry EU or a self-hosted GlitchTip) with personal data off, browser errors sent through a small route on our own domain, alerts to the `config/platform.php` address.
- Who: OWNER (providers); SESSION (the rest).

### Q-12-05 Backups: key, deletion-proof store, data that may be lost
- Blocks: `PK-12-P3-05`, `P3-06`.
- Disagree: the key is "kept by the owner outside the server" (`PK-12.md:111`) but `backup.sh` encrypts on the server each day; the binary log is on (`:78`) but only daily dumps leave the server, so up to 24 hours can be lost.
- Recommended: asymmetric encryption (`age`), only the public key on the server; store credentials that can write but not delete, retention by the store's rules; the owner accepts up to 24 hours or the binary logs leave every hour.
- Who: OWNER (acceptable loss, store); SESSION (mechanism).

### Q-12-06 SSH from the owner's address only, while GitHub deploys
- Blocks: `PK-12-P3-01`, `P3-03`.
- Disagree: the firewall opens 22 to the owner's address (`PK-12.md:22`); deploys run from GitHub's runners, whose addresses change (`:24`, `:99`, `deploy-staging.yml:84` to `:92`).
- Recommended: 22 open, key only, fail2ban, a deploy user with no sudo; recorded as a plan change.
- Who: SESSION (OWNER if a paid VPN is wanted).

### Q-12-07 The deploy workflows and the database users
- Blocks: `PK-12-P2-02`, `P3-03`.
- Disagree: after `P2-02` the app's user cannot `CREATE` or `ALTER`, yet `deploy-staging.yml:92` migrates with it until `P3-03`; `P3-03` adds `deploy.yml` without replacing `deploy-staging.yml`; the plan says `main`, the default branch is `claude/epic-goodall-vxb26a` (`deploy-staging.yml:15`); the `.env` "from the provider's secret store" (`PK-12.md:87`) most VPS providers do not have.
- Recommended: `P2-02` moves staging's migrations to the deploy user; `P3-03` replaces `deploy-staging.yml`; both `.env` files root-owned, mode 0640.
- Who: SESSION.

### Q-12-08 The journal triggers in practice
- Blocks: `PK-12-P2-01`.
- Disagree: with the binary log on, creating a trigger without `SUPER` needs `log_bin_trust_function_creators=1` (MySQL error 1419; to verify); a reversal also changes `updated_at`, which a "posted → reversed only" trigger would refuse; CI and `scripts/dev-services.sh` connect as root, and the users the tests need are not in the step's Files.
- Recommended: set the variable in `mysql-production.cnf` and in CI and dev; no `DEFINER`; the trigger allows `updated_at`; add `ci.yml` and `dev-services.sh` to the Files.
- Who: SESSION.

### Q-12-09 Points deferred "to PK-12" that no PK-12 step owns
- Blocks: `PK-12-P3-01`, `P3-02`, `P3-03`, `P5-01`.
- The points: `trustProxies` (`docs/ar/packages-PK-01.md:390`, `:405`); an nginx limit in front of Laravel (`packages-PK-01.md:313`, `packages-PK-02.md:195`); the CSP nonce (`packages-PK-00.md:317`); the minimum browsers (`packages-PK-00.md:135`); a cap on Chromium prints at once (`packages-PK-04.md:65`); the umask and file ownership (audit finding 10); the staging SSH key during the install step (`docs/progress.md`, AUDIT-FX-01); `LOG_LEVEL=debug` in `.env.example` with no rotation.
- Recommended: `P3-01` takes `trustProxies` (only behind a CDN), the nginx limit, the umask, daily log rotation at warning; `P3-02` a `pdf` limiter and about one Chromium per vCPU; `P3-03` a deploy job with no dev install; `P5-01` the nonce; the owner names the minimum browsers.
- Who: SESSION (OWNER for the browsers).

### Q-12-10 Plans on production against the scenario, the gates and the pilot
- Blocks: `PK-12-P6-01`, then `P6-02`, G4, G5.
- Disagree: G2 seeds `PlanSeeder` on production (`PK-12.md:212`), whose registration plan allows 2 users, 1 branch and 14 trial days (`PK-10.md:62`, `:94`); G5 adds a user of each role (`PK-12.md:227`), which `plan_limit_reached` refuses; G4 signs in as the pilot's four roles; the pilot's month and week outlast the trial.
- Recommended: the owner enters the real plans before `P6-01`; the scenario company and the pilot get a plan or a trial extension recorded in S5-06.
- Who: OWNER (prices); SESSION (mechanism).

### Q-12-11 The scenario on production cannot match "every figure"
- Blocks: `PK-12-P6-01`.
- Disagree: `PK-12.md:162`, `:241` compare every figure; the aging and the dashboard are "as of today" (`S3.md:1793`, `S4.md:129`), and `tests.md:190` fixes the clock at 31/01/2027, which production cannot.
- Recommended: compare every dated report on production; leave the "as of today" figures to `ScenarioReportsTest` on the tag.
- Who: SESSION.

### Q-12-12 The pilot's month of documents, and real data before the legal texts
- Blocks: `PK-12-P6-02`.
- Disagree: one month of real documents (`PK-12.md:55`, `:168`) against "PK-12, then one week" (`accounting-saas.md:299`); real data in `P6-02` before the terms and privacy are reviewed in `P6-03`; public registration open from `P3-03`, and S1-02 has no box to accept the terms (`S1.md:149` to `:159`).
- Recommended: a past month entered from the pilot's books; the legal review and a written pilot agreement before `P6-02`; registration closed until `P6-03`, or a terms box on S1-02 (a screen change).
- Who: OWNER.

### Q-12-13 The legal texts, fees and support
- Blocks: `PK-12-P4-01`, `P4-02`, `P6-03`.
- Disagree: no file says who writes the terms and privacy policy; there is no refund or cancellation text, and none says what happens to a leaving company's data (R-12 deletes nothing, a blocked company cannot sign in to export, backups stay 12 months). `P6-03` needs the business registered, VAT registration, a tax invoice for each fee (the program issues none for its own fees), the payment method. The links go "where the screens already place their footer and help links" (`PK-12.md:138`), and no screen has one. The support channel's address, number, hours and person are not chosen.
- Recommended: the session writes placeholder pages marked as drafts and the lawyer writes the final ones; the links go under the forms of S1-01 and S1-02 and into the shell's user menu (still 56 screens); the owner decides retention after leaving and whether the platform owner may export for a blocked company.
- Who: OWNER.

### Q-12-14 Small contradictions of the server script, and the drill servers
- Blocks: `PK-12-P3-01`, `P3-02`, `P3-06`.
- Disagree: "Node for the build only" on the server (`PK-12.md:22`) while CI builds the frontend; "the Arabic fonts the print views name" (`:93`) while `Exporter` embeds IBM Plex Sans Arabic (`backend/app/Support/Export/Exporter.php:39`); `deploy/public/` is not served by nginx's `location /` (`deploy/staging/nginx.conf:52` to `:54`); G2 and `P3-06` each need a temporary server, budget and API not settled.
- Recommended: no Node on the server; one fallback font; explicit nginx locations for the static pages; the drill server billed by the hour and deleted after.
- Who: SESSION (OWNER for the drill budget).

## Count

| Package | Questions | OWNER | SESSION |
| --- | --- | --- | --- |
| Cross-cutting | 8 | 2 | 6 |
| PK-05 | 14 | 2 | 12 |
| PK-06 | 7 | 0 | 7 |
| PK-07 | 10 | 6 | 4 |
| PK-08 | 7 | 4 | 3 |
| PK-09 | 8 | 1 | 7 |
| PK-10 | 12 | 5 | 7 |
| PK-11 | 7 | 2 | 5 |
| PK-12 | 14 | 9 | 5 |
| **Total** | **87** | **31** | **56** |

A question counts as OWNER when any part of it needs the owner or the accountant; several of them have a session part too (Q-05-09, Q-07-08, Q-09-06, Q-10-01, Q-10-02, Q-10-09, Q-12-04, Q-12-05, Q-12-09, Q-12-10, Q-12-14). A question whose owner part is only conditional ("OWNER if a paid VPN is wanted") counts as SESSION. Eight OWNER questions only ask the owner or the accountant to confirm a written safe default, which a session can build on meanwhile: Q-05-06, Q-07-03, Q-07-04, Q-07-05, Q-07-07, Q-08-04, Q-08-07, Q-09-06.

## The five most urgent

1. **Q-X-01**: without a standing rule, the chain stops at `PK-05-P1-01`, the next package step after PK-04's screens.
2. **Q-X-02**: no session can push a tag, so every `P8-01` and production releases need the owner's hand or a changed rule.
3. **Q-X-05**: one lock order before `PostingService::post` is written (`PK-05-P3-03`); changing it later touches every document.
4. **Q-X-03** and **Q-X-04**: audit labels and event names, met by the first model of every package from `PK-05-P3-05` and `PK-06-P2-01`.
5. **Q-05-02**: a line amount with more decimals than its currency, met by `EntryCalculator` (`PK-05-P3-01`), and the base of every document after it.

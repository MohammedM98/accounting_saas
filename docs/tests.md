# Tests and automation

Version 1.0 · step `ST-06` · the reference for which tests exist, where they live, what each proves and how they run by themselves. Format: [brief ST-06](briefs/ST-06.md). File and test names are the ones the [packages](packages.md) already give; this file adds only what they leave out, and says so. Rules come from [the rules](rules.md), structure from [the conventions](conventions.md) (C3 for the backend, C6 for the frontend). The hand-calculated scenario is [scenario.xlsx](scenario.xlsx) with its figures in [scenario.json](scenario.json).

Where a package and the brief disagree, the package wins (as the session task says) and the difference is listed in section 12.

## Contents

1. Layers
2. Rule tests
3. Isolation test
4. Role test
5. Architecture tests
6. Invariants
7. Scenario test
8. Playwright
9. CI
10. Test data
11. `scripts/check.sh`
12. Differences between the brief and the packages
13. The scenario

---

## 1. Layers

Every backend test is Pest (conventions C3). Every test name that proves a rule starts with its code (`R-01 …`, `V-17 …`, `SB-05 …`), so `php artisan test --filter='V-2[0-6]'` lists a rule's cases and the output can be matched to [the rules](rules.md).

| Layer | Where (conventions C3, C6) | What it may touch | Time for the whole layer |
| --- | --- | --- | --- |
| Unit | `backend/tests/Unit/<Module>/`, `backend/tests/Unit/Support/` | One class: `Money`, a calculator (`InvoiceCalculator`), an entry builder, a model's scope and casts. The database only for a model test (scopes, keys, checks), inside a transaction that is rolled back | under 30 seconds |
| Feature | `backend/tests/Feature/<Module>/`, `backend/tests/Feature/Security/` | The HTTP API as a signed-in user (`actingAs`), the database (MySQL 8, `RefreshDatabase`), Redis for the rate limits; never an outside service (mail and the error monitor are faked) | under 5 minutes |
| Rule tests | `backend/tests/Rules/R01Test.php` … `R12Test.php` | The API, the services, the models, the query builder and raw SQL: every door to the rule. The race cases use real processes through `accounting:probe` with `DatabaseTruncation`, because two connections must see committed rows | under 3 minutes, the races included |
| Architecture tests | `backend/tests/Arch/` | Only the source files of `app/` and `database/migrations`, and their own fixtures in `backend/tests/Arch/fixtures/` (Pest `arch()` rules and the file scans of `Scan.php`) | under 20 seconds |
| Invariants | `backend/app/Modules/Accounting/Console/BooksCheck.php` (`php artisan books:check`) and its test `backend/tests/Feature/Accounting/BooksCheckTest.php` | Reads every company's rows; writes nothing. Run after every test that uses the database (section 6) | adds at most 20% to the feature layer |
| The scenario | `backend/tests/Feature/Reports/ScenarioReportsTest.php`, `backend/tests/Support/Scenario.php`, `backend/tests/Feature/Trade/TradeScenarioTest.php` | One company built from `docs/scenario.json` by the services of PK-01 to PK-08 (section 7); every report endpoint | under 30 seconds |
| Frontend unit | `frontend/src/**/*.test.ts(x)` (Vitest, Testing Library, the MSW mocks of `frontend/src/test/mocks/`) | One component or screen with the API mocked; no network | under 1 minute |
| Playwright | `frontend/e2e/*.spec.ts`, `frontend/playwright.config.ts` | A real browser (Chromium) against the real backend and a fresh database seeded with the demo company (section 8) | under 10 minutes for both widths |

What a test may never do: call the network outside the test servers, depend on today's date (section 10), depend on the order tests run in, or leave a row that breaks an invariant (the hook of section 6 fails it).

## 2. Rule tests

Every rule of [the rules](rules.md) sections 1 and 2 has a test that tries to break it. The test is written first and seen to fail with its guard removed (each package's P6 step says "seen to fail"). The R tests go below the API too: the service, the model, the query builder and raw SQL.

### 2.1 Fixed rules R-01 to R-12

| Rule | Test file | Test names (from the packages) | The attack |
| --- | --- | --- | --- |
| R-01 Entries balance | `backend/tests/Rules/R01Test.php` (PK-05) | `R-01 refuses 100 against 99.99 through the API and the service`, `R-01 refuses a one-line entry`, `R-01 refuses 0.06 and accepts 0.01 with a rounding line`, `R-01 the database refuses changed totals and zero totals on a posted entry`, `R-01 postNew of a document cannot skip the balance`, `R-01 the limit grows with the lines of an invoice's or a return's entry only` | Posts 100 against 99.99 through `POST /journal-entries/{id}/post` and through `PostingService::post()` directly; posts a one-line entry; a USD entry 0.06 apart (refused) and 0.01 apart (a `rounding` line added); updates `total_debit` of a posted entry by raw SQL and sets both totals to zero, and the database check refuses both (from PK-12 on the `mysql_deploy` connection, so the check is proven behind the journal guard); a document's `postNew` with unequal lines; the same 20 USD lines 0.10 and 0.11 apart as each of the four invoice types (posted with their `rounding` line, refused), and 0.06 apart as a manual and as an opening entry (refused) |
| R-02 A posted entry is never edited or deleted | `backend/tests/Rules/R02Test.php` (PK-05, PK-12) | `R-02 refuses PUT and DELETE of a posted entry`, `R-02 the model refuses every change of a posted entry and line`, `R-02 the builder refuses every write`, `R-02 a reversal leaves the original byte for byte`; PK-12 adds `R-02 raw SQL as the app user cannot change, add or remove a line of a posted entry`, `R-02 raw SQL cannot delete a posted entry or change its date`, `a draft's lines stay free`, `a reversal still passes the guard`, `a reversal that also changes another column is refused` | `PUT` and `DELETE` on a posted entry; `save()`, `update()`, `delete()`, `forceDelete()` on a posted entry and on a posted line, inside and outside the posting guard; the query builder's `update`, `delete`, `insert`, `upsert`, `increment`; a cascade delete of a line; a hash of the original's rows before and after its reversal; from PK-12, raw SQL as the application user against the database triggers |
| R-03 A locked period accepts nothing | `backend/tests/Rules/R03Test.php` (PK-05, PK-07, PK-08) | `R-03 refuses a post, a document post, a draft and a reversal dated in a locked period`, `R-03 only the closing entry passes a locked period`, `R-03 a post and a lock at the same time never cross`; PK-07 adds `R-03 refuses an invoice and a return dated in a locked period`; PK-08 adds `R-03 refuses a voucher and every cheque event dated in a locked period` | Locks March, then a manual post, a `postNew`, a draft save and a reversal dated 10 March; `postClosing` the only one that passes; a post and a lock of the same period in two processes at once (`accounting:probe post` and `lock`), checking the post lands before the lock or is refused, never a line after `locked_at` (invariant 10) |
| R-04 A document and its entry are one transaction | `backend/tests/Rules/R04Test.php` (PK-05, PK-07, PK-08) | `R-04 a failed year close changes nothing`, `R-04 a postNew that fails half-way leaves no row`; PK-07 adds `R-04 an approval refused by posting changes nothing`, `R-04 an invoice approval refused at each posting rule changes nothing`, `R-04 a fault after the head leaves the invoice a draft`, `R-04 a failed return leaves its original as it was`; PK-08 adds `R-04 a voucher refused by posting changes no invoice and creates no cheque`, `R-04 a voucher, a reversal, a deposit and a bounce refused half-way change nothing`. The import's door is in `ImportTest` (`V-34 a fault half-way writes nothing`) | Approves an invoice whose account was switched off after the draft was saved; injects a fault inside `PostingService` after the head is written (a test binding that throws); checks the document is still a draft with no `number`, no `journal_entry_id`, the sequence's `next_number` unmoved, no `journal_entries` row, no cheque, no event, no release and no invoice changed |
| R-05 Posting only to final, active accounts | `backend/tests/Rules/R05Test.php` (PK-05) | `R-05 refuses a group, a switched-off and another company's account at every door`, `R-05 refuses an account that became a group after the draft` | A line on a group account, on a switched-off account and on another company's account id: through the API (422 from the scoped `exists`), the service, and a raw insert refused by the composite foreign key `(tenant_id, account_id)`; an invoice whose line account became a group after the draft |
| R-06 A line keeps its currency, rate and base amount | `backend/tests/Rules/R06Test.php` (PK-05) | `R-06 a posted line keeps 3.70 when the rate changes, is added or deleted`, `R-06 the model and the builder cannot change a posted line's rate or base amount` | Posts a USD line at 3.70, then edits that day's rate to 3.80, adds a later rate and deletes one; checks the line, its base amount and the trial balance are unchanged; changes `exchange_rate` and `base_debit` through the model and the builder |
| R-07 Numbers run with no gap and no repeat | `backend/tests/Rules/R07Test.php` (PK-03, PK-05, PK-07, PK-08) | `R-07 four processes taking five numbers each get 1 to 20 with no gap`, `R-07 two posts at once get two numbers, no gap, no repeat`, `R-07 a failed transaction gives its number back`, `R-07 a new series starts at 1`, `R-07 next outside a transaction throws`; PK-05 adds `R-07 four processes posting five entries each get JV 1 to 20`, `R-07 a failed post gives its number back`; PK-07 adds `R-07 four processes approving five invoices each get SI 1 to 20`; PK-08 adds `R-07 four processes posting five vouchers each get RV 1 to 20` | Four real processes (`sequence:probe`, then `accounting:probe`) taking numbers at once; a transaction failing after its number; a new fiscal year; a draft keeps `number` NULL; query 9 of `books:check` after each |
| R-08 Companies are isolated | `backend/tests/Rules/R08Test.php` (PK-01, every package adds its routes), `backend/tests/Support/IsolationMap.php`, `backend/tests/Support/TwoCompanies.php`; `backend/tests/Arch/TenancyTest.php` | `R-08 every route answers 404 or empty to another company`, `R-08 a route missing from the map fails`; PK-09 adds `R-08 two companies with the same books see only their own figures`; PK-11 adds `R-08 a queued export of B never reads A` | Section 3: every route of `route:list` with the other company's ids; every report, export and queued job as company B searched for any id of A; a raw insert pointing at another company's row refused by the composite keys |
| R-09 Amounts are decimal everywhere | `backend/tests/Rules/R09Test.php` (PK-00, then every package), `backend/tests/Unit/Support/MoneyTest.php`, `backend/tests/Unit/Support/AmountRuleTest.php`; `backend/tests/Arch/MoneyTest.php` | `R-09 refuses 1e3 and 10.12345 with invalid_amount`, `R-09 a resource gives money as a four-decimal string`, `R-09 the rule tests of PK-00 carry their rule code in their names` (the routes, table and Resource of the test in `backend/tests/Support/TestRoutes.php`); PK-05 adds `R-09 "0.1" three times on a line totals "0.3000"`, `R-09 every money field of every resource is a four-decimal string`; PK-06 adds `R-09 the money of parties and cash accounts is a four-decimal string at zero, below zero and at fourteen digits`; PK-07 adds `R-09 invoice totals are four-decimal strings`; unit: `R-09 adds 0.1 three times to exactly 0.3000`, `R-09 accepts 14 digits and 4 decimals and refuses 1e3, 10.12345 and 15 digits` | Sends `"0.1"` three times on a line; sends `1e3`, `"10.12345"` and 15 digits; reads every money field of every resource; the scan of section 5 on the code |
| R-10 One gateway to the journal | `backend/tests/Rules/R10Test.php` (PK-05, PK-12); `backend/tests/Arch/PostingGatewayTest.php` | `R-10 only PostingService writes the journal`, `R-10 the guard is closed after a post that throws`; arch: `only YearCloseService calls postClosing`, `only document services call reverseForDocument` | `JournalEntry::create()` and `JournalLine::create()` from outside the service; the query builder; a post that throws half-way, then `create()` again in the same process (the flag must be off); the static scan of section 5 |
| R-11 Everything is audit-logged, and the log never changes | `backend/tests/Rules/R11Test.php` (PK-03, every package adds its actions); `backend/tests/Arch/AuditTest.php` | `R-11 a created, updated and deleted row each write one row with old and new values`, `R-11 no password or two-factor secret is ever written`, `R-11 a rolled-back action leaves no row`, `R-11 update and delete of a log row throw`, `R-11 no PUT, PATCH or DELETE route exists for the log`, `R-11 every row of every audited model of PK-01 to PK-03 has its created row once the demo company is seeded`, `R-11 the rule tests of PK-03 carry their rule code in their names`; arch: `every model is audited` | Runs each audited action and counts exactly one new row with its values; a rolled-back action; `update()` and `delete()` on a log row; the route list searched for a write route on the log; the seeded demo company's rows of every model using `Audited`, each with its `created` row |
| R-12 Nothing with history is deleted | `backend/tests/Rules/R12Test.php` (PK-01, every package adds its tables) | `R-12 refuses to delete a branch a user points at`, `R-12 allows deleting a branch nothing points at`, `R-12 no route deletes a user, a currency or a company`, `R-12 the branch endpoint answers has_history`, `R-12 refuses to delete a group with children`, `R-12 refuses to delete a year whose series gave a number`, `R-12 an exchange rate may be deleted`, `R-12 the restrict keys refuse a raw delete of an account, a currency and a year with history`, `R-12 no route deletes a period on its own`, `R-12 refuses to delete a cost center a posted line names`, `R-12 refuses to delete a party, a tax and a cash account with history`, `R-12 refuses to delete a party, a tax and a cost center an invoice names`, `R-12 a posted voucher, a cheque and an event are never deleted`, `R-12 a subscription row is never deleted` | `DELETE` on every record with a reference (409 `has_history`, the row stays) and on a never-used one (deleted); a raw `DELETE` refused by the restrict foreign keys |

### 2.2 Validation rules V-01 to V-34

The file and the first test name are the ones in [the rules](rules.md); later packages add cases to the same file under the same code.

| Rule | Test file | Test name | The attack |
| --- | --- | --- | --- |
| V-01 | `backend/tests/Feature/Accounting/AccountsTest.php` | `V-01 refuses a second account with the same code` | `1100` twice in one company (refused), once in another (accepted); a raw insert hits the unique key |
| V-02 | `backend/tests/Feature/Accounting/AccountsTest.php` | `V-02 refuses a parent that is final, of another type, or a child` | A final parent, a revenue group under an asset, the account's own child |
| V-03 | `backend/tests/Feature/Accounting/AccountsTest.php` | `V-03 keeps type, group flag and currency of an account with postings` | Posts a line, then changes type, group flag, normal balance and currency; a revenue account limited to USD |
| V-04 | `backend/tests/Feature/Accounting/JournalEntriesTest.php` | `V-04 refuses an inactive account on a draft line` | A switched-off account on a draft line, an invoice line and a voucher counter account |
| V-05 | `backend/tests/Feature/Accounting/FiscalYearsTest.php` | `V-05 refuses overlapping years and makes gap-free periods` | An overlapping year, 13 months, a start on the 15th; two creations at once (`accounting:probe`) |
| V-06 | `backend/tests/Feature/Accounting/PeriodsTest.php` | `V-06 locks in order and unlocks only the last` | March before February; unlocks February after March; unlocks a period of a closed year |
| V-07 | `backend/tests/Feature/Accounting/FiscalYearsTest.php` | `V-07 closes only a fully locked, balanced year` | A year with one open period; closes a ready year twice |
| V-08 | `backend/tests/Feature/Accounting/ExchangeRatesTest.php` | `V-08 refuses zero, duplicate and base-currency rates` | `0`, `-1`, two USD rates on one date, an ILS rate; an ILS line sent with rate `2` |
| V-09 | `backend/tests/Feature/Accounting/CurrenciesTest.php` | `V-09 keeps the base currency after the first posting` | Changes the base after one entry; switches the base currency off |
| V-10 | `backend/tests/Feature/Accounting/JournalEntriesTest.php` | `V-10 refuses a line with both sides, no side or a negative side` | Lines (100, 100), (0, 0), (−5, 0); a raw insert hits the check |
| V-11 | `backend/tests/Feature/Accounting/JournalEntriesTest.php` | `V-11 saves an unbalanced draft and refuses to post it` | Saves 100 against 90 (201), posts it (422 `entry_unbalanced`) |
| V-12 | `backend/tests/Feature/Accounting/JournalEntriesTest.php` | `V-12 refuses dates outside any year and in a closed year` | A date before the first year; a date in a closed year |
| V-13 | `backend/tests/Feature/Accounting/JournalEntriesTest.php` | `V-13 refuses group, inactive and foreign cost centers and the cheque accounts` | A group, a switched-off and another company's cost center; a manual line on `notes_receivable` |
| V-14 | `backend/tests/Feature/Accounting/JournalEntriesTest.php` | `V-14 matches the account currency and asks for a rate` | An ILS line on a USD-only bank; a USD line with no rate |
| V-15 | `backend/tests/Feature/Accounting/JournalEntriesTest.php` | `V-15 asks for the partner on control accounts` | A `receivables` line with no partner; one naming a supplier; a receipt with counter account `receivables` |
| V-16 | `backend/tests/Feature/Accounting/JournalEntriesTest.php` | `V-16 reverses once and never a document's entry`; PK-05 adds `V-16 two reversals at once make one` | Reverses twice; reverses an invoice's entry from the journal; a reversal in a locked period; two reversals in parallel |
| V-17 | `backend/tests/Feature/Trade/PartnersTest.php` | `V-17 keeps codes unique, kinds set and control accounts fixed` | A duplicate code; neither kind; a new receivable account after an approved invoice |
| V-18 | `backend/tests/Feature/Accounting/TaxesTest.php` | `V-18 refuses bad rates and accounts` | Rates `-1` and `100.0001`; a group account; a revenue account as the sales account |
| V-19 | `backend/tests/Feature/Trade/CashAccountsTest.php` | `V-19 ties one cash account to one asset account in its currency` | A liability account; an account open to any currency; an account used by another cash box |
| V-20 | `backend/tests/Feature/Trade/InvoicesTest.php` | `V-20 refuses empty invoices and bad lines` | No lines; quantity 0; price −1; a discount above the line; approving a zero total |
| V-21 | `backend/tests/Feature/Trade/InvoicesTest.php` | `V-21 needs an active customer for sales and an active supplier for purchases` | A supplier on a sales invoice; a switched-off customer; switched off between save and approve |
| V-22 | `backend/tests/Feature/Trade/InvoicesTest.php` | `V-22 refuses a due date before the invoice date` | A due date one day early; a raw insert hits the check |
| V-23 | `backend/tests/Feature/Trade/InvoicesTest.php` | `V-23 ignores client totals and calculates its own` | `total: "1.0000"` with 3 × 333.33 at 16%; a tax-inclusive 116.00 |
| V-24 | `backend/tests/Feature/Trade/InvoicesTest.php`, `backend/tests/Feature/Trade/InvoiceApprovalRaceTest.php`, `backend/tests/Feature/Trade/VouchersTest.php` | `V-24 refuses to edit or delete an approved invoice`, `V-24 refuses to edit or delete a posted voucher`; PK-07 adds `V-24 two approvals of one draft at once make one` | `PUT` and `DELETE` on an approved invoice and a posted voucher; two approvals in parallel |
| V-25 | `backend/tests/Feature/Trade/ReturnsTest.php`, `backend/tests/Feature/Trade/ReturnApprovalRaceTest.php` | `V-25 returns no more than was sold`; PK-07 adds `V-25 two returns of one line approved at once never return more than was sold` | A return from a draft, from another partner's and another currency's invoice; 3 of 5 then 3 more; two returns in parallel |
| V-26 | `backend/tests/Feature/Trade/InvoicesTest.php` | `V-26 refuses the same supplier number twice`; PK-07 adds `V-26 the database refuses the same supplier number twice` | The same number for one supplier (refused) and another (accepted); a raw insert |
| V-27 | `backend/tests/Feature/Trade/VouchersTest.php` | `V-27 refuses zero amounts and over-allocation` | Amount 0; 100 allocated 60 + 50; a receipt from a supplier |
| V-28 | `backend/tests/Feature/Trade/VouchersTest.php` | `V-28 settles only the open balance of a matching invoice` | 1,200 against 1,160; a receipt against a purchase invoice; another partner's and another currency's invoice; an invoice dated after the voucher; two vouchers of 1,000 in parallel |
| V-29 | `backend/tests/Feature/Trade/VouchersTest.php` | `V-29 matches currencies and keeps cash boxes at zero or above` | A USD voucher through an ILS box; 600 from a box of 500; a back-dated payment that makes an earlier day negative; a manual entry below zero |
| V-30 | `backend/tests/Feature/Trade/ChequesTest.php` | `V-30 needs complete cheques that add up` | A cheque without a number; two cheques of 400 on 1,000; a cheque voucher with no partner; a cheque due before its voucher; an outgoing number twice on one bank |
| V-31 | `backend/tests/Feature/Trade/ChequesTest.php` | `V-31 follows the allowed path in date order` | Collects a cheque in hand; bounces a collected one; two deposits in parallel; a collection dated before its deposit; reverses a cheque voucher |
| V-32 | `backend/tests/Feature/Core/UsersTest.php` | `V-32 keeps emails unique, the owner in place and the plan limit` | An email of another company; the registering owner switched off; the only owner's role changed; a third user on `max_users = 2` |
| V-33 | `backend/tests/Feature/Platform/SubscriptionTest.php` | `V-33 makes an expired company read-only` | Every write route of `route:list` on an expired company (423); every `GET`, the export, the subscription routes and the user's own password, two-factor and sessions routes (success) |
| V-34 | `backend/tests/Feature/Platform/ImportTest.php` | `V-34 refuses the whole file when one row is wrong`; PK-11 adds `V-34 two imports of one year at once make one entry`, `V-34 a fault half-way writes nothing` | 50 rows with one unknown code, one group account, one off by 0.01 and one on `notes_receivable`; a second import before the first is reversed; two imports in parallel |

### 2.3 Security baseline SB-01 to SB-12

Each item's Test line of [the rules](rules.md) section 3 is the full description; this table names the file and the test, and the package that first builds it.

| Item | Test file (package) | Test names |
| --- | --- | --- |
| SB-01 Sign-in required | `backend/tests/Feature/Security/RoutesTest.php` (PK-00, `PK-00-P5-01`); `backend/tests/Feature/Security/AuthenticationTest.php` (PK-01) | `SB-01 no route is outside the public list or the sign-in group`; `SB-01 every route but the public list needs sign-in` |
| SB-02 Every endpoint is authorized by an ability | `backend/tests/Feature/Security/AuthorizationTest.php`, `backend/tests/Arch/PolicyTest.php` (PK-02) | `SB-02 every action is refused to a role without the ability` |
| SB-03 Every query is limited to the company | `backend/tests/Rules/R08Test.php` (PK-01) | the R-08 tests, shared, and every endpoint's own other-company test (conventions C3) |
| SB-04 All input passes a Form Request | `backend/tests/Arch/InputTest.php` (PK-00); `backend/tests/Feature/Security/MassAssignmentTest.php` (PK-02, then PK-04 to PK-08 add their routes) | `SB-04 every controller with input takes a Form Request`; `SB-04 ignores tenant_id, is_owner and is_platform_owner on the user routes`, and each later package's `SB-04 ignores … on the … routes`; rules SB-04's `SB-04 ignores fields that are not listed` is their sum |
| SB-05 Rate limits | `backend/tests/Feature/Security/RateLimitTest.php` (PK-01; PK-02 adds the `forgot-password` and `two-factor` limiters, SEC-FX-09 `excel-export`, PK-07 `upload`, PK-11 `export` and `import`) | `SB-05 limits sign-in, registration, verification and API calls` (`PK-01-P3-03`); rules SB-05's `SB-05 limits sign-in, registration, verification, reset, two-factor and API calls` names the whole item (`PK-01-P1-01` added registration and verification) |
| SB-06 Cookies, CSRF and CORS | `backend/tests/Feature/Security/ConfigTest.php` (PK-00, `PK-00-P5-01`); `backend/tests/Feature/Security/SessionTest.php` (PK-01) | `SB-06 the session cookie is HttpOnly, Secure and SameSite=Lax on a server`; `SB-06 refuses requests without CSRF and from other origins` |
| SB-07 Passwords and sessions | `backend/tests/Feature/Security/SessionTest.php` (PK-01; PK-02 the password change); `backend/tests/Feature/Core/TwoFactorTest.php` (PK-03 the two-factor requirement) | `SB-07 locks after five failures and ends sessions on password change`; `SB-07 refuses every company route to a user without two-factor when the company requires it` |
| SB-08 Responses list their fields | `backend/tests/Feature/Security/ResponseTest.php` (PK-00) | `SB-08 leaks no secret and no internal error`; `PK-00-P6-01` adds `SB-08 a 409 or 423 raised without a code answers with a code and its Arabic message`, `SB-08 a body past the size limit answers file_invalid on the field file`, and every other test of the file is named with SB-08 |
| SB-09 Uploads | `backend/tests/Feature/Security/UploadTest.php`, `backend/tests/Feature/Core/AttachmentRaceTest.php` (PK-07) | `SB-09 refuses wrong files and serves only to the company`; `SB-09 two uploads at once never make an 11th file` |
| SB-10 No raw HTML, and the security headers | `backend/tests/Feature/Security/HeadersTest.php`, `frontend/e2e/csp.spec.ts`, `frontend/e2e/shell.spec.ts`, `frontend/src/test/production-build.test.ts` (PK-00) | `SB-10 sets every security header`, `SB-10 both web servers send the same five headers on every answer`; `SB-10 the pages run under the policy and nothing is refused`, `SB-10 an open select locks the page behind it under the policy`; `SB-10 user text is never run as HTML`; `SB-10 index.html has no inline script or style, which the policy would refuse` |
| SB-11 Security events are logged | `backend/tests/Feature/Security/SecurityLogTest.php` (PK-03) | `SB-11 logs every security event`, `SB-11 the own profile and the email link each write one updated row`, `SB-11 a rolled-back security action leaves no row` |
| SB-12 Secrets, debug and dependencies | `scripts/check.sh`, `backend/tests/Feature/Security/ConfigTest.php`, `frontend/src/test/production-build.test.ts` (PK-00) | the audits and the secret scan of `check.sh`; `SB-12 runs with debug off in production`; `a production build has no /dev route and no MSW code` |

## 3. Isolation test

`backend/tests/Rules/R08Test.php` › `R-08 every route answers 404 or empty to another company` (PK-01, `PK-01-P6-01`).

- **The data.** `backend/tests/Support/TwoCompanies.php` builds two companies with the same data: the same chart, year, parties, documents and numbers, so an id of A is a real record and a wrong filter cannot pass by chance.
- **The routes.** The test reads `Route::getRoutes()` (the list `php artisan route:list` prints) and keeps every route under `/api/v1` that is not on the public list of SB-01 and not under `/api/v1/platform`. For each, `backend/tests/Support/IsolationMap.php` says how to build company A's ids for its parameters (`{id}`, `{account}`, a body id such as `partner_id`, a filter such as `filter[account_id]`).
- **The call.** Company B's owner calls every `GET`, `PUT`, `PATCH`, `DELETE` and action route (`POST …/{id}/post`, `/approve`, `/reverse`, `/lock`, `/deposit` …) with A's ids. A route with an id in its path expects 404 `not_found`; a list or report expects an empty `data` or a `validation_failed` on the filter (the scoped `exists` rule); a write naming A's id in its body expects 422 on that field. After each call, A's row is read back unchanged.
- **New routes are covered by themselves.** `R-08 a route missing from the map fails`: a route in the route list with no entry in `IsolationMap.php` fails the test, so a package cannot add a route without its isolation case. Each package's P6 step adds its rows (PK-01 to PK-11), as the packages' step lists say.
- **Below the API.** The composite foreign keys `(tenant_id, x_id)` refuse a raw insert that points at A's row; the exports, reports and a queued job run as B are searched for any id of A (PK-09, PK-11).

## 4. Role test

`backend/tests/Feature/Security/AuthorizationTest.php` › `SB-02 every action is refused to a role without the ability`, `SB-02 a route missing from the map fails` (PK-02, `PK-02-P6-01`), with `backend/tests/Unit/Core/AbilitiesTest.php` › `the matrix equals the table of conventions C5`.

- **Generated from conventions C5.** `AbilitiesTest` parses the abilities table of `docs/conventions.md` and checks the seeded roles hold exactly those abilities, so the table and the code cannot drift.
- **Every route, every role.** `backend/tests/Support/AbilityMap.php` names the ability each route asks for. For every route of the route list and each of the four roles (owner, accountant, data entry, viewer), the test signs in a user of that role and calls the route with valid data: when the role has the ability the answer is 200 or 201 (or the route's own 409 or 422, never 403); when it has not, 403 `forbidden`, and nothing was written. From PK-10 the platform owner is a fifth column: 403 on every company route, and only the platform owner on `/api/v1/platform`.
- **New routes are covered by themselves.** A route missing from `AbilityMap.php` fails the test.
- **The screens.** A button for an action the role may not do is not shown (conventions C6); the shell test `frontend/e2e/shell.spec.ts` › `each role sees its sections and home` checks it in the browser.

## 5. Architecture tests

All in `backend/tests/Arch/`. Each scan runs on its fixture in `backend/tests/Arch/fixtures/` first and must fail there (`it fails on its fixture`), then on `app/` (`it passes on app/`), so a scan that finds nothing cannot pass by accident. The only exceptions are the lines of `backend/tests/Arch/allow-list.php`, reviewed in PK-01.

| Test file | What it proves | Package |
| --- | --- | --- |
| `PostingGatewayTest.php` | No class outside `App\Modules\Accounting\Services\PostingService` uses the write methods of the journal models, and no string with `journal_entries` or `journal_lines` sits inside `DB::table(`, `insert`, `update` or `delete` anywhere else in `app/` (R-10); `names every write method of Eloquent` holds the scan's write list against the installed framework (`PK-00-P5-01`); `only YearCloseService calls postClosing`, `only document services call reverseForDocument` | PK-00, PK-05 |
| `MoneyTest.php` | No `float` type hint, `(float)`, `floatval(`, `round(`, `number_format(`, and no `+ - * /` on a variable named like an amount (`amount`, `total`, `debit`, `credit`, `balance`, `price`, `rate`) in `app/Modules`; nor a float cast by name (`'float'`, `'double'`, `'real'`), `bc*`, `array_sum(`, `array_product(`, `sum(`, `avg(` or `average(` called on anything (`->sum(`, `Invoice::sum(`) there, since `Money` is the one place that calculates and `sum` returns a float (`PK-00-P7-01`, from `ponytail-audit`); the amount names also take `cost`, `tax`, `discount`, `net`, `fee` and `vat`, but not a name ending in `_id`, `_ids` or `_count`; no `->float(` or `->double(` in `database/migrations` (R-09). The frontend lint forbids `parseFloat` and `Number(` on amount fields (`frontend/src/test/lint.test.ts`) | PK-00 |
| `TenancyTest.php` | Every Eloquent model anywhere in `app/` except `Tenant` and `Plan` uses `BelongsToTenant`; `withoutGlobalScope`, `withoutGlobalScopes` and `DB::table(` only in the allow-list (R-08); in `app/Modules`, a join (method or static) whose arguments never name the joined table's `tenant_id` (`partners.tenant_id`, or its alias's), a connection by type (`Connection`, `ConnectionInterface`, `DatabaseManager` and the like) and the container names `'db'` and `'db.connection'`, are refused too (`PK-00-P7-01`, from `ponytail-audit`); `names every method of Eloquent that drops the company scope` holds the scan's list against the installed framework (`PK-00-P5-01`) | PK-00 |
| `ControllerTest.php` (added by this file) | Controllers do not query and do not calculate: no class in `app/Modules/*/Http/Controllers` calls `DB::`, `::query(`, `::where(`, `->where(`, `::find(`, `->get(`, `->sum(` or `Money::` (conventions C3: authorize, call one service method, return a resource) | PK-00 (section 12, point 4) |
| `InputTest.php` | `SB-04 every controller with input takes a Form Request` | PK-00 |
| `ResponseShapeTest.php` | Every controller returns an API Resource, never a model (conventions C3) | PK-00 |
| `PolicyTest.php` | `SB-02 no policy names a role` | PK-02 |
| `AuditTest.php` | `every model is audited` (R-11) | PK-03 |
| `PureCalculatorsTest.php` | `InvoiceCalculator` and the entry builders make no query (V-23) | PK-07 |
| `PlatformIsolationTest.php` | `the platform module imports nothing of Accounting or Trade` | PK-10 |
| `DataExportCoverageTest.php` | `every company-owned table is in the export map`, `the map names no global table but plans`, `the excluded columns exist` | PK-11 |

## 6. Invariants

The ten invariants of [the rules](rules.md) section 5 are one artisan command, `php artisan books:check` (`backend/app/Modules/Accounting/Console/BooksCheck.php`, PK-05), with one SQL file per query in `backend/app/Modules/Accounting/Invariants/`. Each query returns the rows that break it; an empty result is a pass. Options: `--tenant=<id>` checks one company. Exit code 0 when every query is empty, 1 otherwise, with the company, the invariant number and the ids in the output.

| Invariant | Built in | Its tests in `backend/tests/Feature/Accounting/BooksCheckTest.php` |
| --- | --- | --- |
| 1 Every booked entry balances, has two lines, totals equal lines | PK-05 | `query 1 finds an entry whose lines do not equal its totals` |
| 2 The trial balance balances, per company and year | PK-05 | `query 2 finds an unbalanced year` |
| 3 A partner's control-account balance equals its documents | PK-06, extended in PK-07 and PK-08 | `query 3 runs with no invoice, voucher or cheque table`, `query 3 leaves manual lines out`, `query 3 finds an invoice whose total differs from its receivable line`, `query 3 finds a receipt whose receivable line differs` |
| 4 `notes_receivable` equals the cheques in hand | PK-08 | `query 4 finds notes_receivable apart from the cheques in hand` |
| 5 `cheques_under_collection` equals the cheques deposited | PK-08 | `query 5 and query 6 find their accounts apart from their cheques` |
| 6 `notes_payable` equals the cheques issued | PK-08 | `query 5 and query 6 find their accounts apart from their cheques` |
| 7 A cash account equals its ledger; a cash box never ends a day below zero | PK-06, extended in PK-08 | `query 7 finds a cash box below zero at the end of a day`, `query 7 runs with no voucher or cheque table`, and the voucher case of PK-08 |
| 8 One booked entry per approved invoice and posted voucher; `paid_amount` equals live allocations | PK-08 | `query 8 finds an invoice whose paid_amount differs from its live allocations` |
| 9 Numbers run 1 … n with no gap | PK-05, extended in PK-07 | `query 9 finds a gap in JV numbers`, `query 9 runs with no invoices or vouchers table`, `query 9 finds a gap in SI numbers` |
| 10 No line on a group account, outside its period, or in a locked period after the lock | PK-05 | `query 10 finds a line on a group account and a post after the lock` |

Also `a clean company gives no row and exit code 0` and `--tenant checks one company`. Each fixture breaks its invariant with raw SQL through the test allow-list (from PK-12, on the second connection `mysql_deploy`, which the journal guard lets through).

**After every test.** `backend/tests/Pest.php` holds an `afterEach` hook that runs `books:check` after every test that uses the database and fails that test on any row (PK-05, `PK-05-P3-12`). Tests that take numbers with no document on purpose (PK-03, PK-04) and the fixtures of `BooksCheckTest` that break the books to prove the check finds it are in the Pest group `books-unchecked`, which the hook skips; no other test may join that group, and the group is listed in each package record.

**Every night.** `routes/console.php` schedules `books:check` for every company every night at 03:30 `Asia/Hebron` on staging and production, on one server and never twice at once (02:30 does not exist on the night Palestine moves its clocks forward). A failure sends one alert to the owner naming the company and the invariant, never an amount (`backend/app/Modules/Accounting/Notifications/BooksCheckFailed.php`, PK-12; tests in `backend/tests/Feature/Accounting/BooksCheckAlertTest.php`: `a broken company sends one alert naming it and the invariant`, `clean books send nothing`, `the alert holds no amount`).

## 7. Scenario test

The company of [scenario.json](scenario.json) is built and every report is compared with the file to the cent.

- `backend/tests/Feature/Reports/ScenarioReportsTest.php` (PK-09, `PK-09-P6-01`): `the trial balance of every month equals the scenario`, `the income statement equals the scenario`, `the balance sheet equals the scenario before and after the lock`, `the tax report equals the scenario`, `the party statements and aging equal the scenario`, `the dashboard equals the scenario`.
- `backend/tests/Support/Scenario.php` reads `docs/scenario.json` and builds the company in the order of its `events`, from the file's `chart.added`, `partners`, `cash_accounts`, `exchange_rates`, `invoices` (with their `items`, and `original_invoice` and `original_line` for the return), `vouchers` (with `cash_account` and `allocations`) and `cheques` (with their `voucher`): registration with base currency ILS, the fiscal year 2027 (twelve periods), account `1101` limited to ILS, the group `1110` and the banks `1111` (USD) and `1112` (ILS) of `chart.added`, the cash accounts, the parties, the USD rates, then each document by its service, posted or approved, then the January lock. Right after registration it records a paid period through 31/12/2027 with the helper of `PK-10-P3-02`, so no write of the scenario meets V-33 when the clock moves past the trial ([decision 96](decisions.md)). It uses the services of PK-01 to PK-08 and the HTTP endpoints, never a factory and never a raw insert, so the numbers come from the code that users run. The opening balances (`entries[0]`) are an `opening` entry posted by `PostingService::postNew` until PK-11 (the manual journal API never takes `opening`), then the import of a file built from `entries[0]` (`ImportTest` › `the scenario's opening balances import and the reports still match`).
- After each event it runs `books:check` (all ten queries clean) and compares the entry it made with `entries[]`: number, type, every line's account, partner, currency, rate, debit, credit, base debit and base credit.
- Event 15: after the lock, a manual entry dated 30/01/2027 is posted and must answer 409 `period_locked`, and the next `JV` number stays `JV-2027-00016` (`january.refused`).
- The sections of `reports` use the field names of the API answers of PK-08 and PK-09 (`totals`, `closing_balance`, `figures.cash_total.value`, `top_expenses[].account.code` …); a field the API gives and the file leaves out (the `previous` and `change` of the dashboard, the account names) is not compared.
- Then every report of `reports` with the clock set to 31/01/2027 (section 10): the trial balance, income statement, balance sheet (before and after the lock: the same), tax report with its ledger check, the account statements of `1101`, `1112` and `1111` (in USD), the party statements of `C-001`, `C-002` and `S-001`, the debt aging, and the dashboard figures. Every amount is compared as a string with four decimals.
- `backend/tests/Feature/Trade/TradeScenarioTest.php` (PK-08) keeps its three tests and takes its numbers from the same file in PK-09.
- The scenario is run once more by hand on production in PK-12 (`PK-12-P6-01`): every report with a stated date or range; the "as of today" figures (the aging, the dashboard's counts and cheques) stay with this test on the released commit, since production's clock cannot be fixed.

## 8. Playwright

`frontend/playwright.config.ts` has two projects, `desktop` (1440 × 900) and `phone` (390 × 844, touch), both Chromium, locale `ar`, time zone `Asia/Hebron`; every spec runs in both. The page is checked to be `lang="ar" dir="rtl"`. Its `webServer` entry builds the frontend with `VITE_SHOW_DEV_PAGES=1` (so the dev pages and the flow wireframes of `PK-00-P4-11` can be opened) and starts it with `npm run preview -- --port 4173 --strictPort`; `baseURL` is `http://127.0.0.1:4173`, so `npx playwright test` needs only the backend to be running already, at `http://127.0.0.1:8000` with `FRONTEND_URL=http://127.0.0.1:4173`: the preview server sends `/api` and `/sanctum` there, as the stack's web server does (`frontend/vite.config.ts`). The specs run one at a time (one worker), because they share one database; the reset refuses any database whose name does not end in `_e2e` (`DB_DATABASE=accounting_e2e` for both the backend and Playwright), so a local run never empties the dev database. `design-review.spec.ts` is not a gate, so it is left out when `CI` is set. The backend runs on a fresh database with `php artisan migrate:fresh --seed` (the demo company of section 10), and `frontend/e2e/support/backend.ts` resets it before each file. Traces are off unless a failing test is run again with `--trace on`.

| Flow (plan B11) | Spec files and tests (from the packages) |
| --- | --- |
| F1 Sign in | `frontend/e2e/sign-in.spec.ts` › `F1 signs out and in`, `a wrong password shows invalid_credentials`; `frontend/e2e/users.spec.ts` › `F1 with two-factor reaches home`, `the owner adds users and each sees their sections`, `a switched-off user is signed out` |
| F2 New company setup | `sign-in.spec.ts` › `F2 registers a company and lands signed in`; `frontend/e2e/settings.spec.ts` › `F2 registers and lands on the settings`, `a new default branch moves the badge`, `require two-factor sends a user to the two-factor tab`, `the audit log shows the changes`; `frontend/e2e/chart-and-year.spec.ts` › `F2 opens the seeded chart`, `adds a bank under the seeded banks group`, `a USD rate shows as the latest`, `the first year makes 12 periods`, `January locks and February cannot be unlocked first`; `frontend/e2e/parties.spec.ts` › `adds a cash box and a bank on their own accounts`, `adds a customer and a supplier`, `a control-account line needs its partner`, `the party's balance shows in the list`, `a cash box cannot go below zero`; `frontend/e2e/import-export.spec.ts` › `F2 imports opening balances after a failed check`, `a reversed opening entry allows a new import`, `the owner downloads the export` |
| F3 Sale to cash | `frontend/e2e/invoices.spec.ts` › `F3 approves a sales invoice and prints it`, `the totals come from the server`, `an attachment uploads and downloads`; `frontend/e2e/vouchers.spec.ts` › `F3 receives by cheque and posts`, `a bounced cheque makes the invoice owed again`, `the statement and the aging agree`, `a reversed receipt gives the invoice back its balance` |
| F4 Purchase to payment | `invoices.spec.ts` › `F4 approves a purchase invoice and refuses its number twice`; `vouchers.spec.ts` › `F4 pays and the cash box cannot go below zero` |
| F5 Return | `invoices.spec.ts` › `F5 returns part of an invoice` |
| F6 Accounting and month end | `frontend/e2e/journal.spec.ts` › `F6 posts a balanced entry and lands on its view`, `an unbalanced entry is refused on posting`, `the ledger shows the running balance`, `a reversal cancels in the ledger`, `a locked period refuses a new entry`; `frontend/e2e/reports.spec.ts` › `the dashboard opens the income statement of a month`, `F6 ends in a locked period from the trial balance`, `the balance sheet balances`, `print and export answer files`, `data entry reaches only the party reports` |
| The shell and every page | `frontend/e2e/flows.spec.ts` › `F1 to F6 can each be clicked from the first page to the last` (the wireframes of PK-00); `frontend/e2e/shell.spec.ts` › `each role sees its sections and home`, `error variants show`, `SB-10 user text is never run as HTML`, `no horizontal scroll at 390`; `frontend/e2e/print.spec.ts` › `the print layout fits A4 right to left`; `frontend/e2e/csp.spec.ts` › `SB-10 the pages run under the policy and nothing is refused`, `SB-10 an open select locks the page behind it under the policy`; `frontend/e2e/subscription.spec.ts` › `a trial shows its days`, `an expired company is read-only`, `the platform owner records a paid period`, `a blocked company is signed out`; `frontend/e2e/guide.spec.ts` › `every page of the guide opens and its screenshots load`; `frontend/e2e/design-review.spec.ts` (screenshots for the owner, not a gate) |

The critical screens are the five pattern screens of conventions C6 (S1-08, S1-09, S2-06, S2-07, S2-09), the invoice form and view, the voucher form, the cheque list and every report; each is reached by at least one spec above in both widths. On the phone project every spec also checks `no horizontal scroll at 390` on the pages it visits.

## 9. CI

### 9.1 `.github/workflows/ci.yml`

Written in `PK-00-P3-01`; the `e2e` job is added in `PK-01-P6-02`, when the first Playwright test against the backend exists. Until `frontend/e2e/` holds a spec against the backend, the job is not in the file (it is never present and allowed to fail). Until then the `checks` job runs the specs that need no backend, `flows.spec.ts` (`PK-00-P4-11`), `print.spec.ts` (`PK-00-P4-19`), `csp.spec.ts` (`PK-00-P5-01`) and `shell.spec.ts` (`PK-00-P6-02`, the shell on `GET /api/v1/me` answered by `page.route`), as its last step; `PK-01-P6-02` moves them into the `e2e` job.

```yaml
name: CI
on:
  push:
  pull_request:
  workflow_call:            # the nightly workflow calls this file
concurrency:
  group: ${{ github.workflow }}-${{ github.ref }}   # "Nightly-…" when called, so a push never cancels the nightly run
  cancel-in-progress: true
permissions:
  contents: read

jobs:
  checks:
    runs-on: ubuntu-24.04
    timeout-minutes: 30
    services:
      mysql:
        image: mysql:8.0
        env:
          MYSQL_DATABASE: accounting_test
          MYSQL_ROOT_PASSWORD: root
        ports: ["3306:3306"]
        options: >-
          --health-cmd="mysqladmin ping -proot" --health-interval=5s --health-timeout=5s --health-retries=20
      redis:
        image: redis:7
        ports: ["6379:6379"]
        options: >-
          --health-cmd="redis-cli ping" --health-interval=5s --health-timeout=5s --health-retries=20
    env:
      DB_CONNECTION: mysql
      DB_HOST: 127.0.0.1
      DB_PORT: 3306
      DB_DATABASE: accounting_test
      DB_USERNAME: root
      DB_PASSWORD: root
      REDIS_HOST: 127.0.0.1
      CHROMIUM_PATH: /usr/bin/google-chrome # the runner's Chrome prints the PDF exports (decision 80)
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: "8.3"
          extensions: bcmath, intl, mbstring, pdo_mysql, redis, zip
          coverage: none
      - uses: actions/setup-node@v4
        with:
          node-version: "22" # the web image builds on node:22 (deploy/compose/web.Dockerfile)
          # The npm cache needs the lock file, which exists from the frontend step on.
          cache: ${{ hashFiles('frontend/package-lock.json') != '' && 'npm' || '' }}
          cache-dependency-path: frontend/package-lock.json
      - uses: actions/setup-python@v5
        with:
          python-version: "3.12"
      - run: pip install openpyxl==3.1.5
      - name: Backend dependencies
        working-directory: backend
        run: composer install --no-interaction --prefer-dist --no-progress && cp .env.example .env && php artisan key:generate
      - name: Frontend dependencies
        if: hashFiles('frontend/package-lock.json') != ''
        working-directory: frontend
        run: npm ci
      - name: Gitleaks (pinned, checksum verified)
        run: |
          curl -sSfL -o "$RUNNER_TEMP/gitleaks.tar.gz" https://github.com/gitleaks/gitleaks/releases/download/v8.21.2/gitleaks_8.21.2_linux_x64.tar.gz
          echo "5bc41815076e6ed6ef8fbecc9d9b75bcae31f39029ceb55da08086315316e3ba  $RUNNER_TEMP/gitleaks.tar.gz" | sha256sum -c -
          sudo tar -xzf "$RUNNER_TEMP/gitleaks.tar.gz" -C /usr/local/bin gitleaks
      # The first start of the runner's Chrome is slow, by a varying amount, and an export stops at 30 seconds
      # (UI-FX-11): it is started once here, with Exporter's flags, and `time` prints how long that took.
      - name: First start of Chrome, timed
        run: |
          folder="$(mktemp -d)"
          export HOME="$folder" XDG_CONFIG_HOME="$folder" XDG_CACHE_HOME="$folder"
          echo '<!doctype html><title>blank</title>' > "$folder/page.html"
          time timeout -k 5 120 "$CHROMIUM_PATH" --headless --disable-gpu --disable-dev-shm-usage --disable-extensions \
            --disable-background-networking --disable-component-update --disable-default-apps --disable-sync \
            --no-first-run --no-default-browser-check --user-data-dir="$folder/profile" \
            --host-resolver-rules='MAP * ~NOTFOUND' --proxy-server=http://127.0.0.1:9 --proxy-bypass-list='<-loopback>' \
            --no-pdf-header-footer --print-to-pdf="$folder/page.pdf" "file://$folder/page.html"
          head -c 5 "$folder/page.pdf" | grep -q '%PDF-'
      # One command runs every check, the same as on a developer's machine (section 11):
      # docs and scenario, Pint, Larastan, Pest (unit, feature, rules, arch, the books:check hook, the scenario),
      # composer audit, ESLint, tsc, Vitest, the build, npm audit, the secret scan.
      - name: All checks
        run: ./scripts/check.sh

  e2e:
    needs: checks
    runs-on: ubuntu-24.04
    timeout-minutes: 30
    services:
      mysql:
        image: mysql:8.0
        env:
          MYSQL_DATABASE: accounting_e2e
          MYSQL_ROOT_PASSWORD: root
        ports: ["3306:3306"]
        options: >-
          --health-cmd="mysqladmin ping -proot" --health-interval=5s --health-timeout=5s --health-retries=20
      redis:
        image: redis:7
        ports: ["6379:6379"]
        options: --health-cmd="redis-cli ping" --health-interval=5s --health-retries=20
    env:
      DB_CONNECTION: mysql
      DB_HOST: 127.0.0.1
      DB_PORT: 3306
      DB_DATABASE: accounting_e2e
      DB_USERNAME: root
      DB_PASSWORD: root
      REDIS_HOST: 127.0.0.1
      FRONTEND_URL: http://127.0.0.1:4173 # the preview server of playwright.config.ts (section 8)
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: "8.3"
          extensions: bcmath, intl, mbstring, pdo_mysql, redis, zip
      - uses: actions/setup-node@v4
        with:
          node-version: "22" # the web image builds on node:22 (deploy/compose/web.Dockerfile)
          cache: npm
          cache-dependency-path: frontend/package-lock.json
      - name: Backend
        working-directory: backend
        run: |
          composer install --no-interaction --prefer-dist --no-progress
          cp .env.example .env && php artisan key:generate
          php artisan migrate:fresh --seed --force   # fails fast if the database is not reachable
          php artisan serve --port=8000 > /tmp/backend.log 2>&1 &
          curl -sSf --retry 30 --retry-connrefused --retry-delay 1 -o /dev/null http://127.0.0.1:8000/up
      - name: Frontend
        working-directory: frontend
        run: npm ci && npx playwright install --with-deps chromium
      - name: Playwright, desktop and phone
        working-directory: frontend
        run: npx playwright test --trace off
      - if: failure()
        uses: actions/upload-artifact@v4
        with:
          name: playwright-report
          path: |
            frontend/playwright-report/
            /tmp/backend.log
            backend/storage/logs/
```

The job `stack` is added by `PK-00-P4-20` (owner's decision 2): after `checks`, on `ubuntu-24.04`, it runs `./scripts/stack.sh up`, `./scripts/stack.sh smoke` and `./scripts/stack.sh down`, so the production-like Docker Compose stack that stands in for staging during PK-00 and PK-01 is proven on every push. `smoke` prints `migrate:status` and the tables of the stack's database (gate G2 reads them there), and runs the Pest group `stack` (`HeadersTest` › `SB-10 the frontend index.html carries the headers`, against the stack's address); `backend/phpunit.xml` leaves that group out of the ordinary `php artisan test`, which has no web server to ask, so it is never a skipped test.

### 9.2 `.github/workflows/nightly.yml`

Written with `ci.yml` in `PK-00-P3-01` (its race list grows as each package adds races); runs every night at 01:00 UTC on the main branch, and by hand.

```yaml
name: Nightly
on:
  schedule:
    - cron: "0 1 * * *"
  workflow_dispatch:
permissions:
  contents: read
jobs:
  full:
    uses: ./.github/workflows/ci.yml
  races:
    runs-on: ubuntu-24.04
    timeout-minutes: 45
    # Ten runs in a row of the whole list take about an hour, over the limit, so four jobs share it.
    strategy:
      fail-fast: false
      matrix:
        tests:
          - R03Test R07Test FiscalYearsTest PeriodsTest
          - JournalEntriesTest PartnersTest TaxLockOrderTest
          - CashBoxRaceTest InvoicesTest InvoiceApprovalRaceTest ReturnApprovalRaceTest AttachmentRaceTest VouchersTest ChequesTest ImportTest
          - BranchRaceTest DeletedRowRaceTest PostingServicePostTest
    services:
      mysql:
        image: mysql:8.0
        env: { MYSQL_DATABASE: accounting_test, MYSQL_ROOT_PASSWORD: root }
        ports: ["3306:3306"]
        options: --health-cmd="mysqladmin ping -proot" --health-interval=5s --health-retries=20
      redis:
        image: redis:7
        ports: ["6379:6379"]
        options: --health-cmd="redis-cli ping" --health-interval=5s --health-retries=20
    env: { DB_CONNECTION: mysql, DB_HOST: 127.0.0.1, DB_PORT: 3306, DB_DATABASE: accounting_test, DB_USERNAME: root, DB_PASSWORD: root, REDIS_HOST: 127.0.0.1 }
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with: { php-version: "8.3", extensions: "bcmath, intl, mbstring, pdo_mysql, redis, zip", coverage: none }
      - working-directory: backend
        run: |
          composer install --no-interaction --prefer-dist --no-progress
          cp .env.example .env && php artisan key:generate
          # The race tests that exist so far (the list grows with the packages). Pest has no --repeat,
          # so each run is a fresh process; any failing run fails the job.
          filter=""
          for t in ${{ matrix.tests }}; do
            if [ -n "$(find tests -name "$t.php")" ]; then filter="${filter:+$filter|}$t"; fi
          done
          if [ -z "$filter" ]; then echo "No race test exists yet."; exit 0; fi
          for i in $(seq 1 10); do php artisan test --filter="$filter"; done
```

Pest 4 has no `--repeat` option, and a filter that matches no test fails, so the job runs only the listed race tests that exist, ten times in a row in a shell loop (a repetition, never a retry: the first failing run fails the job); until the first one exists it prints that no race test exists yet. The `full` job reuses `ci.yml` through its `workflow_call:` trigger. Every job sets `DB_CONNECTION: mysql`, so no test, and above all no race, ever runs on SQLite. GitHub emails the owner when a scheduled run fails; it is fixed the next working day in the stage that owns it (plan B8). The nightly `books:check` on production data is not a CI job: it is the Laravel schedule of section 6.

### 9.3 What blocks a merge

The jobs `checks`, `e2e` and `stack` are required status checks. Nothing in any of these jobs may be allowed to fail: no `continue-on-error`, no `|| true`, no retry loop, no test marked skipped. A Pest `todo()` is allowed only when it names the later package that fills it (`todo('PK-10')`), and the P7 gate G1 of that package fails while it is still a todo. A flaky test is a failing test: it is fixed or its race is made deterministic, never retried until green.

### 9.4 Branch protection (set by the owner by hand in GitHub, `PK-00-P3-01` writes the checklist)

On the main branch: require a pull request before merging, with one approval (the owner); require the status checks `checks`, `e2e` and `stack` to pass (each added to the list only once its job exists and has reported once: `checks` from `PK-00-P3-01`, `stack` from `PK-00-P4-20`, `e2e` from `PK-01-P6-02`, so no pull request waits for a check that never runs), and the branch to be up to date before merging; require conversation resolution; block force pushes and deletion; apply the rules to administrators too. No one pushes to the main branch directly.

## 10. Test data

- **Factories.** One factory per model in `backend/database/factories/`, written with its migration in each package's P2 step. A factory makes a valid row of the current company (`TenantContext` set by the test) and never makes a posted entry or an approved document by itself: booked states come only through the services, so no test can hold an entry that `PostingService` would refuse. States are named after the document's life (`->draft()`, `->switchedOff()`).
- **The demo company.** `backend/database/seeders/DemoCompanySeeder.php` (started in PK-01, grown by each package) builds one company through the services: the seeded chart, the year 2026, users of the four roles (passwords from the environment, never in the file), `VAT16`, the ILS cash box on `1101`, the USD bank on `1111`, three customers and two suppliers, and a few documents of each kind; from PK-10 a yearly paid period on the registration plan `starter`, so it is never read-only ([decision 96](decisions.md)). `php artisan migrate:fresh --seed` gives it; Playwright and the walkthroughs (gate G5) use it.
- **Fixed dates.** `backend/tests/Pest.php` sets the clock before every test with `$this->travelTo(Carbon::parse('2026-03-15 10:00:00', 'Asia/Hebron'))`, the middle of the year the package examples use. A test that needs another moment moves the clock itself (`travelTo`); the scenario test sets 31/01/2027. Factories use fixed dates in 2026, never `now()` or a random date. The frontend tests use `vi.setSystemTime(new Date('2026-03-15T08:00:00Z'))`, and Playwright sets the browser clock with `page.clock.setFixedTime` to the same moment.
- **Fixed ids.** No test depends on an auto-increment id; it reads the id of what it made.

## 11. `scripts/check.sh`

One command for every step, on a developer's machine and in CI. It runs what exists, so it can run from the first planning step. It needs Python 3 with `openpyxl` (`pip install openpyxl==3.1.5`, the version CI pins) for the scenario check.

| When | What it runs |
| --- | --- |
| Phase A (planning, now) | `python3 scripts/check-docs.py` (the plan files agree; every R and V code is named in this file); `python3 scripts/scenario.py check` (`docs/scenario.json` equals the Python calculation, and the values of `docs/scenario.xlsx` agree with it and every check cell is zero) |
| From PK-00 | Also: backend `vendor/bin/pint --test`, `vendor/bin/phpstan analyse`, `php artisan test` (unit, feature, rule, architecture tests, with the invariants hook from PK-05), `composer audit`; frontend `npm run lint`, `npm run typecheck`, `npm test -- --run`, `npm run build`, `npm audit --audit-level=high`; the secret scan (gitleaks) |
| From PK-05 | `php artisan test` runs `books:check` after every test (section 6) |
| From PK-09 | `php artisan test` includes `ScenarioReportsTest` against the committed `docs/scenario.json` |

It prints `ALL CHECKS PASSED` only when every part passed. Playwright is not in `check.sh`, because it needs the backend and frontend running: it runs in the CI job `e2e` and, on a developer's machine, with `cd frontend && npx playwright test --trace off`. Changing the scenario: edit the inputs in `scripts/scenario.py`, run `python3 scripts/scenario.py json` and `python3 scripts/scenario.py xlsx`, recalculate the workbook with LibreOffice (the `xlsx` skill's `recalc.py`), then `check.sh`.

## 12. Differences between the brief and the packages

The package wins in each case (session task of `ST-06`); `ST-07` reviews them.

1. **The scenario test goes through the services, not the API only.** The brief says "through the API only"; `PK-09-P6-01` says "through the services of PK-01 to PK-08", with the opening balances as an `opening` entry posted through `PostingService` until PK-11. This file keeps the package and keeps the brief's real point: never a factory and never a raw insert (section 7).
2. **The isolation test expects 404 or an empty list.** The brief says 404; R-08 and `PK-01-P6-01` say "404 or an empty list", because a list filtered by another company's id is empty or refused on the filter, not 404.
3. **The invariants hook is a Pest `afterEach` hook, not a trait.** The brief says "a trait"; `PK-05-P3-12` puts it in `tests/Pest.php` with the group `books-unchecked`.
4. **"Controllers do not query" had no test.** No package names one, so this file adds `backend/tests/Arch/ControllerTest.php`. It belongs with the other scans of `PK-00-P3-03`, whose Files line names it since `ST-07`.
5. **CI runs `check.sh` plus a Playwright job.** PK-00 writes `ci.yml` as "then `./scripts/check.sh`"; the brief lists the steps one by one. The steps are all inside `check.sh` (section 11), and the `e2e` job and the nightly workflow are added, because Playwright is not in `check.sh` in any package. `PK-00-P3-01` (Files line) names `.github/workflows/nightly.yml` and `PK-01-P6-02` the `e2e` job of `ci.yml` (added in `ST-07`).
6. **The scenario's bank accounts are not in the seeded chart; their group is.** The seeded chart of PK-04 has one cash account (`1101`) and the empty group `1110` "البنوك" (owner's decision 26). The scenario adds `1111` (USD) and `1112` (ILS) under it, as the PK-04 and PK-06 examples already add `1111`.

## 13. The scenario

The workbook [scenario.xlsx](scenario.xlsx) books the fifteen events of the brief under [the rules](rules.md) section 4 and the tables of [the database](database.md). Its sheets are `Events`, `Entries`, `Ledger`, `Trial balance`, `Income statement`, `Balance sheet`, `Tax report`, `Statements`, `Cheques` and `Aging`; the blue cells of `Events` are the brief's inputs and every other number is a formula. `scripts/scenario.py` calculates the same figures a second time in Python, without reading the workbook, and writes [scenario.json](scenario.json); `scripts/scenario.py check` (run by `check.sh`) proves the two agree to the cent and that every check cell is zero.

### 13.1 The company

Base currency ILS, VAT `VAT16` at 16% on `2103` and `1105`, fiscal year 2027 with twelve monthly periods, one branch. Accounts: the seeded chart of PK-04, `1101` limited to ILS, and under its group `1110` "البنوك" the added `1111` "بنك فلسطين - دولار" (USD) and `1112` "بنك فلسطين - شيكل" (ILS). Cash accounts: the cash box on `1101`, the ILS bank on `1112`, the USD bank on `1111`. Parties: customer A `C-001` (ILS), customer B `C-002` (USD), supplier X `S-001` (ILS), on `1102` and `2101`, with no payment terms. USD rates 3.70 on 08/01/2027 and 3.75 on 26/01/2027.

### 13.2 The entries

| Entry | Date | Event | Rule | Lines (base ILS) |
| --- | --- | --- | --- | --- |
| JV-2027-00001 | 01/01 | 1 opening | 4.18 | Dr 1101 10,000.00; Dr 1112 50,000.00; Dr 1102 (A) 5,000.00; Cr 2101 (X) 8,000.00; Cr 3101 57,000.00 |
| JV-2027-00002 | 03/01 | 2 PI-2027-00001 | 4.3 | Dr 5101 20,000.00; Dr 1105 3,200.00; Cr 2101 (X) 23,200.00 |
| JV-2027-00003 | 05/01 | 3 SI-2027-00001 | 4.2 | Dr 1102 (A) 34,800.00; Cr 4101 30,000.00; Cr 2103 4,800.00 |
| JV-2027-00004 | 08/01 | 4 SI-2027-00002, USD at 3.70 | 4.2 | Dr 1102 (B) USD 1,160.00 = 4,292.00; Cr 4101 USD 1,000.00 = 3,700.00; Cr 2103 USD 160.00 = 592.00 |
| JV-2027-00005 | 10/01 | 5 SR-2027-00001 | 4.4 | Dr 4101 2,000.00; Dr 2103 320.00; Cr 1102 (A) 2,320.00 |
| JV-2027-00006 | 12/01 | 6 RV-2027-00001, cash, not allocated | 4.6 | Dr 1101 5,000.00; Cr 1102 (A) 5,000.00 |
| JV-2027-00007 | 14/01 | 7 RV-2027-00002, cheque CHQ-1 | 4.7 | Dr 1103 20,000.00; Cr 1102 (A) 20,000.00 |
| JV-2027-00008 | 15/01 | 8 CHQ-1 deposited in 1112 | 4.8 | Dr 1104 20,000.00; Cr 1103 20,000.00 |
| JV-2027-00009 | 18/01 | 9 CHQ-1 collected | 4.9 | Dr 1112 20,000.00; Cr 1104 20,000.00 |
| JV-2027-00010 | 19/01 | 10 RV-2027-00003, cheque CHQ-2 | 4.7 | Dr 1103 10,000.00; Cr 1102 (A) 10,000.00 |
| JV-2027-00011 | 20/01 | 10 CHQ-2 deposited in 1112 | 4.8 | Dr 1104 10,000.00; Cr 1103 10,000.00 |
| JV-2027-00012 | 22/01 | 11 CHQ-2 bounced | 4.10 | Dr 1102 (A) 10,000.00; Cr 1104 10,000.00 |
| JV-2027-00013 | 24/01 | 12 PV-2027-00001, bank transfer | 4.11 | Dr 2101 (X) 15,000.00; Cr 1112 15,000.00 |
| JV-2027-00014 | 26/01 | 13 RV-2027-00004, USD at 3.75 | 4.6, 4.15 | Dr 1111 USD 1,160.00 = 4,350.00; Cr 1102 (B) USD 1,160.00 at 3.70 = 4,292.00; Cr 4201 58.00 |
| JV-2027-00015 | 28/01 | 14 manual entry, rent | — | Dr 5202 3,000.00; Cr 1112 3,000.00 |
| — | 31/01 | 15 January locked; an entry dated 30/01 | R-03 | refused with 409 `period_locked`; the next number stays JV-2027-00016 |

### 13.3 The final figures (31/01/2027)

| Figure | Amount (ILS) |
| --- | --- |
| Trial balance: period totals | 246,962.00 debit = 246,962.00 credit |
| Trial balance: closing balances | 110,030.00 debit = 110,030.00 credit |
| Revenue (sales 31,700.00 + exchange gain 58.00) | 31,758.00 |
| Expenses (purchases 20,000.00 + rent 3,000.00) | 23,000.00 |
| Net profit | 8,758.00 |
| Balance sheet: total assets | 87,030.00 |
| Liabilities 21,272.00 + equity 57,000.00 + profit not closed 8,758.00 | 87,030.00 |
| Output tax 5,072.00 − input tax 3,200.00 = net tax due | 1,872.00 |
| Customer A owes | 12,480.00 (SI-2027-00001: 34,800.00 − paid 20,000.00 − returned 2,320.00; aged 1–30 days) |
| Customer B | 0.00 USD and 0.00 ILS (SI-2027-00002 paid) |
| Supplier X is owed | 16,200.00 (PI-2027-00001 open 8,200.00, aged 1–30 days; the opening 8,000.00 unlinked) |
| Cash box / ILS bank / USD bank | 15,000.00 / 52,000.00 / 1,160.00 USD = 4,350.00 |
| Cheques | CHQ-1 collected, CHQ-2 bounced; `1103` and `1104` at 0.00 |

The anchors of the brief all hold: VAT on event 3 is 4,800.00; the invoice of event 4 is 4,292.00 ILS; event 13 brings 4,350.00 ILS and a gain of 58.00; after event 11 customer A owes 12,480.00; at the end supplier X is owed 16,200.00 and the ILS bank holds 52,000.00.

### 13.4 Readings taken where the brief is silent

1. The ILS bank and the USD bank are new accounts `1112` and `1111` under the seeded group `1110` (section 12, point 6).
2. No party has payment terms and no invoice a due date, so the aging counts days from the invoice date (PK-08 `DebtAgingQuery`: "else the invoice date").
3. The cash receipt of event 6 is not allocated: an opening balance is not an invoice (V-28), so it stays an unallocated part (rules section 7, point 12).
4. The bounce of event 11 releases the allocation of RV-2027-00003 to SI-2027-00001, at the invoice's rate (rules 4.16); the invoice goes back to an open balance of 12,480.00.
5. Event 10's deposit is its own entry, JV-2027-00011, dated 20/01, so the numbers follow the posting order and the dates.
6. **The sale of event 3 is one line of 15 × 2,000.00**, and the return of event 5 is 1 × 2,000.00 of that line. V-25 makes a return copy the original line's unit price, so a return of 2,000.00 from a single line of 1 × 30,000.00 could not be written; the amounts of the brief are unchanged. The other invoices are one line of quantity 1.
7. The refused entry of event 15 is rent of 100.00 from the ILS bank; any amount would do.
8. The cheques are drawn on "بنك القدس", due on the day they are received.
9. The dashboard figures of the file are the values for January; `previous` and `change` are not given, because there is no year before 2027.

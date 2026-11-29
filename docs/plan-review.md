# Plan review

Version 1.0 · step `ST-07` · the consistency review of every plan file in `docs/`, the last check before the owner approves the plan ([brief ST-07](briefs/ST-07.md)). The owner's questions are in the [Arabic summary](ar/plan-review.md), as one numbered list with the default used for each when there is no answer.

## 1. What was checked

| # | Check | How | Result |
| --- | --- | --- | --- |
| 1 | Counts: 30 tables, 56 screens, 13 packages, 12 R, 34 V, 12 SB, 7 gates, 14 shared components, the tables and screens per package of A7 | `scripts/check-docs.py` (already) | Hold |
| 2 | Ownership: every table, screen and rule in one package, claimed by one step | `check-docs.py` (already) | Hold |
| 3 | Fields: every screen field is a column or marked calculated; every column is used somewhere | `check-docs.py` for the screens (already); a one-off scan for the columns | Hold. The columns no screen shows are the stored markers (`default_marker`, `current_marker`, `base_marker`), foreign keys used by services, and `sessions.payload`, now marked internal |
| 4 | Endpoints: every endpoint a screen calls is in a package contract, and every contract endpoint is called by a screen; one package introduces each | New in `check-docs.py` | Two contract rows had a path without `{id}` (fixed) |
| 5 | Rules: a test in `docs/tests.md` and a building step for every rule; every error code with an Arabic message, a screen and a package | New in `check-docs.py` | SB-01 to SB-12 were named in `tests.md` only by reference, and `number_taken` (R-07) had no screen and no package (fixed) |
| 6 | Abilities: every ability of C5 guards an endpoint, and every endpoint names an ability of C5 | New in `check-docs.py` | Hold |
| 7 | Order: no step needs a later step, no package uses a later table, frontend after backend | `check-docs.py` for step needs (already); a one-off scan for tables and endpoints | Hold. PK-00 builds the shell S1-06 on a mocked `GET /api/v1/me` until PK-01 (PK-00 point 2); PK-04's S2-04 gets the year close from PK-05 (`PK-05-P4-07`); PK-03 refuses the tax keys of the settings until PK-06 creates `taxes` |
| 8 | Flows F1 to F6 walk through the screens with the states of B11 | Read | Hold, with one gap: F6's trial balance step and milestone M2 (week 7) name a trial balance whose screen, S4-03, comes with PK-09 (week 13–14); until then the accountant uses the account balances, the ledger and `books:check` (PK-05 point 6; question 25). F1 lands on the home page of the role (data entry on sales invoices, screens S1 point 12), not always the dashboard. F2's last step, the opening-balance import (S5-02), arrives with PK-11 in week 15; until then the opening entry is a manual `opening` entry. The database adds two states B11 leaves out (a voucher's `reversed`, and the outgoing cheque's `issued`, `cleared`, `returned`); the database wins for state names (C0) |
| 9 | Scenario: every event through the screens and endpoints, entries as rules section 4 | `scripts/scenario.py check` (ST-06) and a read of the 15 events | Hold: events 1 to 15 map to S2-06 (opening and manual entries), S3-06, S3-08, S3-11 (invoices, return), S3-13, S3-14 (vouchers), S3-17 (cheque events) and S2-04 (the lock). The seeded chart has no bank account, so the scenario adds `1110` to `1112` (question 26) |
| 10 | Calendar | `docs/packages.md` section 3 | **Does not fit.** 314 steps in 16 planned weeks ask for 3.9 finished steps every working day; at the assumed 2.5 a day version 1 takes about 28 weeks. No single package fits its weeks. This is question 1 |
| 11 | Words: one name for one thing | Read and a scan of state names | Hold for tables, fields, states, abilities and screens. Seven Arabic words the screens already used were missing from the glossary C9 (fixed). "مرتجع" names three things (a return document, a bounced cheque, a returned outgoing cheque); left for the accountant (question 30) |
| 12 | Amount alignment | New in `check-docs.py` | 65 column rows in S2, S3 and S4 and the direction rule of S1 said "end-aligned"; all now say flush right (C6) |
| 13 | Open points | Every "points for the owner" and "for the accountant" of `docs/` and `docs/ar/` | One list of 44 questions, in [the Arabic summary](ar/plan-review.md) |

## 2. What was fixed

Each fix is in the file that owns the truth; nothing was renumbered and nothing was redesigned.

1. **Amounts flush right** (check 12): screens S1 section 1.2 and every amount column of S2, S3 and S4; S4 point 13, `ui-prompts.md` point 11 and their Arabic summaries say it is settled.
2. **Contract paths** (check 4): PK-06 `PUT /api/v1/journal-entries/{id}` (was without `{id}`), PK-08 `DELETE /api/v1/attachments/{id}` (same).
3. **The preview names the period** (`ui-prompts.md` point 13): `POST /api/v1/journal-entries/preview` (S2-06, PK-05) and `POST /api/v1/invoices/preview` (S3-06, PK-07), the two previews whose confirmation names a period, answer `period` {`id`, `name`}.
4. **Files ST-06 added are named by their steps** (`tests.md` section 12, points 4 and 5): `PK-00-P3-03` builds `backend/tests/Arch/ControllerTest.php`, `PK-00-P3-01` writes `.github/workflows/nightly.yml`, `PK-01-P6-02` adds the `e2e` job to `ci.yml`.
5. **The security baseline in `tests.md`** (check 5): a table of SB-01 to SB-12 with their files and test names, from the rules and the packages. Where the two name the test differently it says so: SB-04's architecture test is `InputTest.php` (PK-00) and its endpoint test `MassAssignmentTest.php` grows from PK-02; SB-05's test in PK-01 covers the PK-01 limiters, and `PK-01-P1-01` updates SB-05's Test line with the registration limit.
6. **`number_taken`** (check 5): PK-03's `Sequence` contract names it; S1's error rule says a `409` code no screen names still shows its message.
7. **Glossary C9** (check 11): the outgoing cheque's صادر، مصروف، مرتجع; the invoice's مدفوعة جزئياً، مدفوعة، ملغاة بمرتجع; and متأخرة.
8. **The statistics strip in C6** (packages.md section 5): the page foundations and `StatsStrip` sit with the shell pieces, outside the 14 shared components, as PK-00 already builds them.
9. **`sessions.payload`** marked internal in the database.

## 3. What `scripts/check-docs.py` now also checks

So that these keep holding during the build:

- every endpoint under `/api/v1` named in a screen file is in a package contract, and every contract endpoint is named by a screen file;
- each endpoint is introduced by exactly one package; a later package writes "(changed)" or "(unchanged)";
- every contract row names an ability of conventions C5 (or says public, signed in or platform owner), and every ability of C5 guards a contract endpoint;
- every error code of rules section 6 is named in a screen file and in a package file;
- no line of a screen file says "end-aligned" (or "align to the end") for an amount, except the one that records the history of the decision;
- `tests.md` names a test for every SB item, as it already did for every R and V.

Each was seen to fail on a planted error before the files were put back.

## 4. Left for the owner and the accountant

The packages already settle most earlier points ([packages](packages.md) section 4 and each package's section 8). What no file can settle alone is in [the Arabic summary](ar/plan-review.md): **25 questions for the owner** (the calendar first) and **19 for the accountant**, each with the default that is built if there is no answer. Of the 15 points of `docs/packages.md` section 5, three were plain inconsistencies and are fixed here (amount alignment, the statistics strip, the files of ST-06); the others are questions 1 to 3, 5 to 11, 29, 41 and 42.

Owner actions that are not questions: protect the main branch in GitHub (`PK-00-P3-01`, `docs/tests.md` section 9.4), agree the accountant's three dates, find the pilot companies, and choose the product name and domain (`docs/steps.md`).

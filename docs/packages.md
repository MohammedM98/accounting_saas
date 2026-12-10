# Packages — index

Version 1.0 · step `ST-04d` · the index of the 13 package files of `docs/packages/`. Weeks are from section A7 and the calendar of section B4 of [the plan](accounting-saas.md); the number of steps is counted from each file. The [Arabic summary](ar/packages.md) holds the same tables.

## 1. The 13 packages in order

Every step starts when the steps its "Needs" line names are ticked; inside a package that is, as a rule, the step before it. Between packages, the standing order of [decision 89](decisions.md) applies, with the parallel lanes of decisions 91, 92 and 102:

- **Standing order (decision 89).** A package's first step (`P1-01`) needs the previous package's last build step that needs no outside party: its last `P6` step other than a review by the accountant or the owner, not its `P7` gates or its `P8` close. The gates and closes queue and run in package order, from `PK-02-P7-01`, as soon as the staging server and the accountant exist: each `P7-01` needs its package's last `P6` step and the previous package's `P8-01`. The accountant's reviews (`PK-04-P6-03`, `PK-05-P6-07`, `PK-09-P6-06`) block only their own package's gates. `PK-12-P6-02`, the first real company's books on production, also needs `PK-11-P8-01`.
- **Closes and tags (decision 90).** A `P8-01` is complete when its record is written and the step is ticked; the tag `pk-nn` is the owner's to-do, listed in the package's Arabic summary. Production moves when the owner publishes a GitHub release `v*`.
- **Lane A (decision 91).** Package N+1's define, database and backend steps run beside package N's screens: N+1's `P1-01` needs N's last `P3` step, and N+1's first `P4` step needs N's last `P6` step of the standing order. Pairs: PK-05/PK-06, PK-06/PK-07, PK-07/PK-08, PK-08/PK-09, PK-10/PK-11. `PK-08-P3-04` also needs `PK-07-P6-02` (both write `R04Test.php`). N's `P5` and `P6` steps write real cases, not `todo`, for what N+1's merged backend provides.
- **Lane B (decision 92).** PK-10's `P1` to `P4` steps run beside PK-05 to PK-09 (`PK-10-P1-01` needs `PK-04-P6-02`; `PK-10-P4-02` needs `PK-09-P4-01`); its walk and tests (`PK-10-P5-01` on) need `PK-09-P6-05`. It shares four files with other packages: `backend/config/registration.php`, `backend/routes/console.php`, `backend/config/read_only_exempt.php` and `backend/app/Providers/RateLimitServiceProvider.php`; the branch that merges later merges the earlier one and keeps both changes.
- **Screens beside their own backend (decision 102).** A package's `P4` step needs the `P3` step that builds its last endpoint, not the last `P3` step, where its files share no code file with the `P3` steps it runs beside; the `P4` steps stay one chain (`router.tsx`), and `P5`/`P6` still follow every `P3` step. Applied to PK-05 (`PK-05-P4-01` needs `PK-05-P3-07`) and PK-10 (`PK-10-P4-01` needs `PK-10-P3-04`). `frontend/src/app/router.tsx` written by two packages' screens at once is merged like the files of lane B.
- **Shared files that are merged, not owned.** `frontend/src/locales/ar.json`, `docs/progress.md`, `docs/decisions.md` and `docs/ar/decisions.md`, `docs/conventions.md`, `docs/rules.md`, `backend/lang/ar/*.php`, and the ticks of a package file: a step appends to them, merges the latest base before it closes, and keeps both sides of a conflict; a decision takes its number from `scripts/next-decision.sh` after that merge.

| Order | Package | File | Weeks (A7) | Calendar weeks (B4) | Steps | Needs | Closes |
| --- | --- | --- | --- | --- | --- | --- | --- |
| 1 | PK-00 Foundation and automation | [PK-00](packages/PK-00.md) | 1 | 1 | 34 | — | the approved design (B3) |
| 2 | PK-01 Companies and sign-in | [PK-01](packages/PK-01.md) | 1 | 2 | 15 | PK-00 | |
| 3 | PK-02 Users, roles and account security | [PK-02](packages/PK-02.md) | 0.5 | 3 | 20 | PK-01 | |
| 4 | PK-03 Settings, numbering and audit log | [PK-03](packages/PK-03.md) | 0.5 | 3 | 19 | PK-02 | M1 Foundation |
| 5 | PK-04 Chart of accounts, currencies and fiscal periods | [PK-04](packages/PK-04.md) | 1.5 | 4–5 | 22 | PK-03 | the accountant's review of the chart (week 4) |
| 6 | PK-05 Journal and posting engine | [PK-05](packages/PK-05.md) | 2.5 | 5–7 | 32 | PK-04 | M2 The books; the accountant's review of the entries (week 7) |
| 7 | PK-06 Parties, taxes and cash accounts | [PK-06](packages/PK-06.md) | 1 | 8 | 24 | PK-05 | |
| 8 | PK-07 Invoices and returns | [PK-07](packages/PK-07.md) | 2 | 9–10 | 29 | PK-06 | |
| 9 | PK-08 Vouchers and cheques | [PK-08](packages/PK-08.md) | 2 | 11–12 | 35 | PK-07 | M3 Daily work |
| 10 | PK-09 Reports and dashboard | [PK-09](packages/PK-09.md) | 2 | 13–14 | 26 | PK-08 | M4 Statements; the accountant's review of the statements (week 14) |
| 11 | PK-10 Subscriptions and platform owner | [PK-10](packages/PK-10.md) | 0.5 | 15 | 23 | PK-04 (`P1` to `P4`, decision 92), PK-09 | |
| 12 | PK-11 Data import and export | [PK-11](packages/PK-11.md) | 0.5 | 15 | 16 | PK-10 | |
| 13 | PK-12 Production launch | [PK-12](packages/PK-12.md) | 1 | 16 | 20 | PK-11 | M5 Launch; version 1 (B7) |
| | **Total** | | **16** | **16** | **315** | | |

Each package has one step in each of `P1` (define), `P5` (security), `P7` (verify: the seven gates) and `P8` (close: the record; the tag is the owner's, decision 90), and as many as it needs in `P2` (database), `P3` (backend), `P4` (frontend) and `P6` (tests).

## 2. Milestones

| Milestone | Planned end of week (B4) | Closed by | What you can show |
| --- | --- | --- | --- |
| M1 Foundation | 3 | `PK-03-P7-01` | A company registers, adds users with roles, and nothing leaks between companies |
| M2 The books | 7 | `PK-05-P7-01`, after `PK-05-P6-07` (the accountant's review) | Manual entries, the ledger and a trial balance, signed off by the accountant |
| M3 Daily work | 12 | `PK-08-P7-01` | Invoices, vouchers and cheques, each posting its entry |
| M4 Statements | 14 | `PK-09-P7-01`, after `PK-09-P6-06` (the accountant's review) | Income statement, balance sheet and tax report that tie together |
| M5 Launch | 16 | `PK-12-P7-01`, after `PK-12-P6-04` (the pilot week) | A pilot company running its real books |

The three reviews by the certified accountant (plan B6) are the steps `PK-04-P6-03` (the chart), `PK-05-P6-07` (the entries) and `PK-09-P6-06` (the statements); the pilot company's week is `PK-12-P6-04`.

## 3. Calendar check

The owner decides the calendar from this section. Section A7 of the plan is not changed here.

### 3.1 Steps against the planned weeks

A working week is five days. "Needed per day" is the pace the planned weeks ask for.

| Package | Steps | Planned weeks | Planned days | Needed per day | Estimate in days | Estimate in weeks | Estimated end of week |
| --- | --- | --- | --- | --- | --- | --- | --- |
| PK-00 | 34 | 1 | 5 | 6.8 | 13.8 | 2.8 | 2.8 |
| PK-01 | 15 | 1 | 5 | 3.0 | 6.6 | 1.3 | 4.1 |
| PK-02 | 20 | 0.5 | 2.5 | 8.0 | 8.6 | 1.7 | 5.8 |
| PK-03 | 19 | 0.5 | 2.5 | 7.6 | 8.2 | 1.6 | 7.4 |
| PK-04 | 22 | 1.5 | 7.5 | 2.9 | 10.4 | 2.1 | 9.5 |
| PK-05 | 32 | 2.5 | 12.5 | 2.6 | 14.4 | 2.9 | 12.4 |
| PK-06 | 24 | 1 | 5 | 4.8 | 10.2 | 2.0 | 14.4 |
| PK-07 | 29 | 2 | 10 | 2.9 | 12.2 | 2.4 | 16.9 |
| PK-08 | 35 | 2 | 10 | 3.5 | 14.6 | 2.9 | 19.8 |
| PK-09 | 26 | 2 | 10 | 2.6 | 12.0 | 2.4 | 22.2 |
| PK-10 | 23 | 0.5 | 2.5 | 9.2 | 9.8 | 2.0 | 24.2 |
| PK-11 | 16 | 0.5 | 2.5 | 6.4 | 7.0 | 1.4 | 25.6 |
| PK-12 | 20 | 1 | 5 | 4.0 | 13.6 | 2.7 | 28.3 |
| **Total** | **315** | **16** | **80** | **3.9** | **141.4** | **28.3** | |

No package fits its planned weeks at a realistic pace, and the planned 16 weeks ask for 3.9 finished steps every working day for 80 days in a row. The packages furthest from their weeks are PK-02, PK-03, PK-10 and PK-11 (half a week each in A7, 16 to 23 steps each) and PK-00 (one week, 34 steps).

### 3.2 The pace assumed, and why

**2.5 steps per working day**, for one full-time developer with Claude. A step is one session (plan B5 and `CLAUDE.md`): read the step and its plan files, write the test and see it fail, write the code, run `./scripts/check.sh`, run `/code-review` and `/ponytail-review` and fix what they find, run the checks again, push, wait for CI, and the owner reads the change before merging (B5: "Read the changes before merging"). A step is sized for up to about 400 changed lines without tests (brief ST-04). That is about two to three hours of the owner's day per step, of which the session's own work is the shorter part and the reading, CI and merge the longer part; seven working hours give two to three steps, and 2.5 is the middle.

On top of the steps, the estimate adds what does not go at that pace:

- **Each `P7` step (the seven gates) counts one full day** instead of 0.4: the walkthrough by hand on staging, the earlier walkthroughs again for G7, `/security-review` and `ponytail-audit`, and the fixes they bring. That adds 0.6 day for each of the 13 packages.
- **Each review by the accountant adds one day** of waiting and of changes asked for (PK-04, PK-05, PK-09).
- **The pilot week of `PK-12-P6-04` adds five working days**: seven nights cannot be shortened, and an accounting error starts the week again.

### 3.3 The estimate

| Pace | Total working days | Total weeks |
| --- | --- | --- |
| 3 steps a day (the fast case: short steps, quick reading) | about 121 | about 24 |
| **2.5 steps a day (the assumed pace)** | **about 141** | **about 28** |
| 2 steps a day (the slow case: long steps, slow reading) | about 172 | about 34 |

Each row is the steps at that pace, plus one full day for each `P7` step, one day for each of the three reviews and five days for the pilot week (section 3.2). At the assumed pace, version 1 takes **about 28 weeks**, not 16: about 12 weeks more, or 1.8 times the plan. The milestones move with it: M1 at about week 7, M2 about week 12, M3 about week 20, M4 about week 22, M5 about week 28. The accountant's three dates (weeks 4, 7 and 14) and the pilot companies' week 16 would move to about weeks 9, 12, 22 and 28.

Ways the owner may choose from, none taken here:

1. **Keep the 16-week scope and move the calendar** to about 28 weeks; tell the accountant and the pilot companies the new dates.
2. **Keep the date and cut scope**, by moving whole packages or screens to the later list (plan B8, "scope pressure"); for example PK-10's platform screens could be replaced for a while by recording subscriptions directly, and PK-11's full export moved after launch. Each cut is a change of plan, made in the plan first.
3. **Merge small steps** where a session finishes one early: the step codes stay (brief ST-04: never renumbered), but one session may close two neighbouring steps of the same stage that share their files. This raises the pace without changing the plan, at the cost of a larger review.
4. **Measure, then decide**: run PK-00 and PK-01 (48 steps), count the steps finished per day, and redo this table with the measured pace before PK-02.

## 4. Owner points settled by PK-09 to PK-12

The points already written in the Arabic summaries of the database, the rules, the screens and PK-00 to PK-08 that these packages must settle are listed, each with the step that settles it, in section 8 of each package file:

| Package | Points | Where |
| --- | --- | --- |
| PK-09 | 15 (screens S4 points 1 to 12, PK-05 points 5 and 6, PK-08's open debts, PK-01's report part of R-08) | [PK-09, section 8](packages/PK-09.md) |
| PK-10 | 19 (database points 2 and 3, screens S1 point 18, S5 points 1 to 9 and 14 and 15, PK-01 to PK-03 points and debts, PK-00's banner) | [PK-10, section 8](packages/PK-10.md) |
| PK-11 | 12 (rules section 7 points 7, 9 and 17, screens S1 point 17, S5 points 10 to 13, PK-01, PK-03, PK-09 and PK-10 debts) | [PK-11, section 8](packages/PK-11.md) |
| PK-12 | 8 (PK-05 point 7, rules R-11 and SB-12, PK-04 point 8, PK-05's nightly alert, PK-00's HSTS, plan A9, PK-11's debt) | [PK-12, section 8](packages/PK-12.md) |

## 5. Points no package settles: for ST-07

These were written as open in earlier files and no package of PK-00 to PK-12 settles them. The plan review of `ST-07` collects them for the owner. **Outcome (`ST-07`):** the amount alignment, the statistics strip and the files of ST-06 were plain inconsistencies and are fixed; every other row is a question, with its default, in [the plan review](ar/plan-review.md) (questions 1 to 3, 5 to 11, 29, 41 and 42; see [plan-review.md](plan-review.md) section 4).

| Point | Source |
| --- | --- |
| A voucher's other account is never a cheque account or a cash ledger: its own rule and error code (now `validation_failed`) | PK-08, point 2; screens S3, point 22 |
| Amounts flush right: correct every screen file that says "end-aligned" | PK-00, point 7; screens S4, point 13 |
| New error codes for refusals that now answer `validation_failed` | screens S1 point 4, S2 point 4, S3 point 3; PK-04 point 6; PK-05 point 4 |
| A `server_error` code for 500 | PK-00, point 11 |
| A server-side check that two-factor is required — **decided (`ST-09`, decision 6): `two_factor_required`, built by PK-03-P3-04** | PK-03, point 4 |
| A `vouchers.reverse` ability in conventions C5 — **decided (`ST-09`, decision 5): added for owner and accountant** | screens S3, point 5; PK-08, point 5 |
| The statistics strip named among the components of C6 | screens S3, point 10 |
| A draft state on cheques | screens S3, point 4; PK-08, point 1 |
| No path in version 1 for a cheque taken back or deposited again, a later allocation, a refund of a party's credit, or revaluation | rules section 7, points 3, 10 and 12; PK-07, point 5; PK-08, points 7 and 8 |
| The lines on receivables and payables without a partner, listed by `trade:partnerless-lines` (a data action for the owner) | PK-06, point 11 |
| The stored names of the first year's periods | PK-04, point 5 |
| "فاتورة ضريبية" and the amount in words on the invoice print, and the boxes of the VAT return (legal questions for the accountant and the lawyer) — **the print decided (`ST-09`, decision 41): "فاتورة ضريبية", both tax numbers, the total in words; the VAT boxes stay as written** | screens S3, point 16; PK-07, point 7; screens S4, point 6 |
| The staging server is needed from week 1, not from PK-01 (an owner action) — **decided (`ST-09`, decision 2): a production-like Docker Compose stack stands in for PK-00 and PK-01; the real server is needed before PK-02's gates** | PK-00, point 8 |
| The `/api/v1/me` routes exempt from V-33, so a read-only user can change their password — **decided (`ST-09`, decision 3): the password, two-factor and sessions routes are exempt** | screens S1, point 18; PK-02, point 6; PK-10, point 1 |
| The calendar of section 3 of this file | this file |

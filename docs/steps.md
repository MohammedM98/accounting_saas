# Steps

The whole project as an ordered list. One step is one session. A step starts only when the one before it is ticked, and it is ticked only after its test and its review (see `CLAUDE.md`, "Closing a step").

To start a step, open a new session on this repository and send:

> Do step `ST-01` from `docs/steps.md`.

Every new session runs on the model Opus 5.5 at medium effort (owner's rule, 29 November 2026).

## Phase 0 — Setup (done)

- [x] `ST-00` Repository folders, the plan with its four decisions closed, project rules in `CLAUDE.md`, the project skills in `.claude/skills/`, the test command `scripts/check.sh`, and MySQL 8 + Redis for cloud sessions (`scripts/dev-services.sh`).

## Phase A — Plan files (no code)

Each step writes one reference file in English in `docs/`, plus a short Arabic summary with the same name in `docs/ar/`. The headings must follow the format given, because `scripts/check-docs.py` counts them.

- [x] `ST-01` **Database** → `docs/database.md`
  - The 30 tables of section A4, each as a heading ``### `table_name` `` followed by a line `Package: PK-nn`, then its columns (name, type, null, default, notes), keys, unique and other indexes.
  - The order of creation, package by package, matching the table counts of section A7.
  - Three ER diagrams in mermaid: system, accounting, trade.
  - Conventions once at the top: `tenant_id` on every company-owned table, `decimal(18,4)` for amounts, `decimal(18,8)` for exchange rates, no soft deletes (an `is_active` flag instead), foreign keys restrict deletion.
  - Design points to state openly for the owner to confirm, because the plan does not say them:
    - `currencies` is created in PK-01 (a company needs a base currency when it registers) and `attachments` in PK-07, so the package counts match A7.
    - A user belongs to one company; email is unique across the platform; the role is `role_id` on the user; `permissions` holds one row per role and ability, with no pivot table.
    - Sign-in uses Sanctum cookie sessions, so only `sessions` and `password_reset_tokens`; two-factor fields are columns on `users`.
    - A document gets its number only when it is posted or approved, inside the same transaction, so numbers have no gaps.
    - A voucher is allocated only to invoices in its own currency in version 1.
    - Default VAT is 16%, editable, to be confirmed by the accountant.
  - Test: `./scripts/check.sh`, and every mermaid diagram renders without error in the installed browser.

- [ ] `ST-02` **Rules** → `docs/rules.md`
  - Fixed rules as headings `### R-01` to `### R-12`, validation rules `### V-01` to `### V-34`, security baseline `### SB-01` to `### SB-12`. Each says what it forbids, where it is enforced (database, `PostingService`, request validation, policy), and the name of the test that tries to break it.
  - The automatic entries: for every document event (invoice approved, return, receipt, payment, cheque received, deposited, collected, bounced, issued, cleared, year close) the debit and credit lines.
  - The accounting invariants checked after every test and every night.
  - Needs: `ST-01`.

- [ ] `ST-03` **Screens** → `docs/screens.md`
  - The 56 screens as headings `### S1-01 Name` … with group counts S1 14, S2 9, S3 19, S4 7, S5 7, each followed by `Package: PK-nn`, then route, roles allowed, fields, actions, states (loading, empty, error), and the API calls it uses.
  - The five pattern screens named.
  - Skills: `ui-ux-pro-max` (run its design-system search for an Arabic accounting product), `frontend-design`.
  - Needs: `ST-01`, `ST-02`.

- [ ] `ST-04` **Packages** → `docs/packages.md`
  - The 13 packages as headings `## PK-00` to `## PK-12`. Each has its tables, screens, rules, the eight stages as coded steps written `- [ ] ` followed by the code in backticks, for example `PK-05-P2-03`, and its own checks for gates G1 to G7.
  - Every coded step is small enough for one session and names its test.
  - Needs: `ST-01`, `ST-02`, `ST-03`.

- [ ] `ST-05` **UI prompts** → `docs/ui-prompts.md`
  - Prompts 1, 2, 3, 3B and 4 for PK-00, then one prompt per screen group, each naming the screens it builds and the shared components it uses.
  - Skills: `frontend-design`, `ui-ux-pro-max`, and `unslop/references/rtl.md` for the Arabic rules.
  - Needs: `ST-03`, `ST-04`.

- [ ] `ST-06` **Tests and automation** → `docs/tests.md` and `docs/scenario.xlsx`
  - One named test for every R and V rule, the company-isolation test, the architecture test, the invariants check, the CI workflow, and the Playwright list for the critical screens.
  - The full scenario of section A8 calculated by hand in `docs/scenario.xlsx`: every entry, and the expected trial balance, income statement, balance sheet and tax report. The trial balance difference must be zero.
  - Skill: `xlsx`.
  - Needs: `ST-02`, `ST-04`.

- [ ] `ST-07` **Consistency review of the whole plan**
  - Read all files together. Every table, screen and rule belongs to exactly one package; counts are 30, 56, 13, 12, 34; no rule without a test; no screen without an API; no broken reference.
  - Fix differences in the file that owns them. Write the Arabic summaries that are missing.
  - Skill: `ponytail-audit` on `docs/`.
  - Needs: `ST-01` to `ST-06`.

- [ ] `ST-08` **Plan page**
  - One page that shows the plan: phases, calendar, packages, ER diagrams, and which step is next.
  - Skills: `artifact-design`, `artifact-diagramming`.
  - Needs: `ST-07`.

**Owner's gate after Phase A:** the owner reads the Arabic summaries and approves the plan. Nothing in Phase B starts before that.

## Phase B onwards — Build

The build steps are the coded steps of `docs/packages.md` (written in `ST-04`), in package order. Each one is a session:

> Do step `PK-00-P1-01` from `docs/packages.md`.

| Order | Package | Weeks |
| --- | --- | --- |
| 1 | PK-00 Foundation and automation | 1 |
| 2 | PK-01 Companies and sign-in | 2 |
| 3 | PK-02 Users, roles and account security | 3 |
| 4 | PK-03 Settings, numbering and audit log | 3 |
| 5 | PK-04 Chart of accounts, currencies and fiscal periods | 4–5 |
| 6 | PK-05 Journal and posting engine | 5–7 |
| 7 | PK-06 Parties, taxes and cash accounts | 8 |
| 8 | PK-07 Invoices and returns | 9–10 |
| 9 | PK-08 Vouchers and cheques | 11–12 |
| 10 | PK-09 Reports and dashboard | 13–14 |
| 11 | PK-10 Subscriptions and platform owner | 15 |
| 12 | PK-11 Data import and export | 15 |
| 13 | PK-12 Production launch | 16 |

A package closes with one more session that runs its seven gates (G1 to G7), `/security-review` and `ponytail-audit`, and files its record.

## What the owner does, in parallel

- [ ] Agree with a certified accountant on three reviews: week 4 (chart of accounts), week 7 (entries), week 14 (reports).
- [ ] Find one or two pilot companies for week 16, with their opening balances.
- [ ] Install on your computer: PHP, Composer, Node.js, MySQL 8, Redis, Git.
- [ ] Rent a small staging server (needed from PK-01).
- [ ] Open an email-sending account and an error-monitoring account.
- [ ] Choose the product name and domain before week 16.

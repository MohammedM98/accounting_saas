# Accounting SaaS — plan and workflow

Version 1.0 · 29 November 2026 · Owner: Mohammed

A cloud accounting program for Arabic-speaking small and medium businesses, sold by subscription, with an Arabic right-to-left interface. Version 1 is 13 packages, 30 tables and 56 screens, built in about 16 weeks by one full-time developer working with Claude.

This one file holds the general plan (Part A) and the workflow to follow from the first day to launch (Part B). The detailed files for the database, rules, screens and packages come after it, one at a time.

## Contents

**Part A — What we are building**

- A1. Scope
- A2. Size at a glance
- A3. Structure of the system
- A4. Database: 30 tables in three groups
- A5. Screens: 56 in five groups
- A6. Roles
- A7. The 13 packages
- A8. What keeps the books right
- A9. Decisions (closed)

**Part B — How we build it**

- B1. The whole workflow
- B2. Phase A — Prepare
- B3. Phase B — Foundation (PK-00, week 1)
- B4. Phase C — Build, one package at a time
- B5. The daily loop
- B6. Who approves what
- B7. What "done" means
- B8. When something changes or breaks
- B9. Phase D — Launch (PK-12, week 16)
- B10. Phase E — Operate and grow
- B11. The flows inside the program
- B12. Which file is used when
- B13. Your first ten actions

---

# Part A — What we are building

## A1. Scope

**In version 1**

| Area | What it holds |
| --- | --- |
| SaaS foundation | Companies and their isolation, users and roles, account security, company settings, audit log, subscriptions, the platform-owner panel |
| Accounting core | Chart of accounts, journal entries and the posting engine, cost centers (as a tree), currencies and exchange rates, fiscal years and periods with locking |
| Cash and banks | Receipt and payment vouchers, cash boxes and bank accounts, incoming and outgoing cheques |
| Customers and suppliers | The party and its account, credit limit and payment terms, statement of account, debt aging |
| Invoices (simplified) | Sales and purchase invoices and their returns. A line is a description, an account, a quantity, a price, a discount, a tax and an optional cost center; prices may be entered tax-inclusive. No products and no stock. Each invoice generates its entry by itself |
| Taxes | Rates, their accounts, and the tax report |
| Reports | General ledger, trial balance, income statement, balance sheet, account statement, dashboard |
| Data | Import of opening balances from Excel, export of all of a company's data |

**Out of version 1**

- All inventory: products, units, warehouses, stock movements, cost of goods sold, stock reports.
- Point of sale, manufacturing, payroll, sales and purchase orders, price lists.

**Later, as separate packages:** bank reconciliation, recurring entries, budgets, fixed assets, government e-invoicing, English interface. Inventory can return later as an optional module, because invoices are designed so that a product line can be added without changing the accounting.

## A2. Size at a glance

| | Count |
| --- | --- |
| Packages | 13 |
| Database tables | 30 |
| Screens | 56 |
| Shared UI components | 14 |
| Fixed rules (R) | 12 |
| Validation rules (V) | 34 |
| Verification gates per package (G) | 7 |
| Duration | About 16 weeks |

## A3. Structure of the system

**Technology**

| Layer | Choice |
| --- | --- |
| Backend | Laravel API |
| Frontend | React + TypeScript + Vite |
| UI components | AlignUI (Tailwind CSS v4 + Radix UI) |
| Database | MySQL 8, amounts as `decimal(18,4)` |
| Multi-tenancy | One shared database, a `tenant_id` column on every company-owned table, filtered automatically |
| Sign-in and permissions | Sanctum, roles and permissions per company |
| Background work | Redis and Laravel queues |
| Tests | Pest, and Playwright for the critical screens |

**Code modules:** Core (companies, users, settings, audit), Accounting (accounts, entries, periods, currencies), Trade (parties, invoices, vouchers, cheques), Reports, Platform (subscriptions, owner panel).

**The one rule of the architecture:** every amount enters the books through a single service, `PostingService`. Invoices, vouchers and cheque events never change balances themselves; each produces a journal entry, and the service refuses any entry that does not balance, falls in a locked period, or posts to a group account.

## A4. Database: 30 tables in three groups

| Group | Tables | Count |
| --- | --- | --- |
| System | tenants, users, branches, roles, permissions, sessions, password_reset_tokens, audit_logs, tenant_settings, document_sequences, attachments, plans, subscriptions | 13 |
| Accounting | currencies, exchange_rates, fiscal_years, periods, accounts, cost_centers, journal_entries, journal_lines, taxes | 9 |
| Trade | partners, cash_accounts, invoices, invoice_items, vouchers, voucher_allocations, cheques, cheque_events | 8 |

Compared with the earlier ERP design, six stock tables are gone, an invoice no longer names a warehouse, and an invoice line names an account instead of a product.

## A5. Screens: 56 in five groups

| Group | Screens | Count |
| --- | --- | --- |
| S1 Foundation | Login, register, password reset, two-factor, app shell, my account, users, roles, branches, company settings, audit log, error pages | 14 |
| S2 Accounting | Chart of accounts, journal entries (list, form, view), cost centers, currencies and rates, fiscal years and periods, general ledger | 9 |
| S3 Trade | Parties, taxes, cash boxes and banks, sales and purchase invoices, returns, vouchers, cheques, statement of account, debt aging | 19 |
| S4 Reports | Dashboard, reports index, trial balance, income statement, balance sheet, account statement, tax report | 7 |
| S5 Platform | Subscription, data import, data export, owner dashboard, companies, company detail, plans | 7 |

## A6. Roles

| Role | What it does |
| --- | --- |
| Owner | Everything, including users, settings, subscription and export |
| Accountant | Accounts, entries, posting and reversing, period locking, all reports |
| Data entry | Creates invoices and vouchers and sees parties; cannot post manual entries or lock periods |
| Viewer | Reads reports and documents only, for an outside auditor or a partner |
| Platform owner | You: plans, companies and subscriptions. Sees no company's books |

## A7. The 13 packages

Each package is a complete slice: its tables, backend, screens, security and tests. Each passes eight stages (define, database, backend, frontend, security, tests, verify, close) and seven verification gates before the next one starts.

| Package | Name | Weeks | Tables | Screens |
| --- | --- | --- | --- | --- |
| PK-00 | Foundation and automation: project, automatic checks, design style, app shell | 1 | 0 | 2 |
| PK-01 | Companies and sign-in | 1 | 6 | 2 |
| PK-02 | Users, roles and account security | 0.5 | 2 | 7 |
| PK-03 | Settings, numbering and audit log | 0.5 | 3 | 3 |
| PK-04 | Chart of accounts, currencies and fiscal periods | 1.5 | 4 | 4 |
| PK-05 | Journal and posting engine | 2.5 | 3 | 5 |
| PK-06 | Parties, taxes and cash accounts | 1 | 3 | 4 |
| PK-07 | Invoices and returns (simplified) | 2 | 3 | 7 |
| PK-08 | Vouchers and cheques | 2 | 4 | 8 |
| PK-09 | Reports and dashboard | 2 | 0 | 7 |
| PK-10 | Subscriptions and platform owner | 0.5 | 2 | 5 |
| PK-11 | Data import and export | 0.5 | 0 | 2 |
| PK-12 | Production launch | 1 | 0 | 0 |
| **Total** | | **16** | **30** | **56** |

The package numbers start again here, because this is a new plan. The earlier ERP files stay as an archive and are not the reference any more.

## A8. What keeps the books right

- **Twelve fixed rules**, each with an automated test that tries to break it: entries balance, posted entries are never edited or deleted, locked periods accept nothing, every document posts its entry in one transaction, posting only on final accounts, every line keeps its currency and rate, numbers run with no gaps, companies are isolated, amounts are decimal, one gateway to the journal, everything is audit-logged, nothing with history is deleted.
- **Accounting invariants** checked after every test and every night on real data: the trial balance balances, customer balances equal the receivables account, cheques in hand equal the notes-receivable account.
- **One full scenario**, calculated by hand once and compared automatically for ever: a new company, opening balances, purchases, sales, a return, cash and cheque receipts, a bounced cheque, a period close, and every report.
- **Seven gates per package:** automated checks, clean database, company isolation, roles, a walkthrough by hand, the numbers, and no regression.
- **A security baseline of twelve items** applied to every route and screen.
- **A certified accountant** reviews the chart of accounts, the automatic entries and the reports before the first customer.

## A9. Decisions (closed 29 November 2026)

| Decision | Value |
| --- | --- |
| Invoices | Simplified invoices are in version 1: 30 tables, 56 screens, about 16 weeks |
| Roles | The four company roles in section A6 are confirmed and fixed. No custom roles in version 1 |
| First market | Palestine. Base currency ILS, with USD and JOD seeded for every new company |
| Database scope | The extended design of `docs/database.md` is version 1 (decided 29 November 2026): invoice-line discount, tax-inclusive prices, cost center on an invoice line, credit limit and payment terms on a party, a tree of cost centers, roles stored per company. Table, screen and package counts do not change; PK-06 and PK-07 carry the extra work |
| Product name | Postponed. A temporary name is read from one configuration value; the real one is chosen before PK-12 |

---

# Part B — How we build it

The project runs in five phases, from an empty folder to paying companies. Inside the build phase, the same eight-stage loop repeats for each of the 13 packages, and a package does not end until seven gates pass.

## B1. The whole workflow

```mermaid
flowchart TD
  A["Phase A · Prepare<br/>decisions, detailed files, tools, people"] --> B["Phase B · Foundation (PK-00)<br/>project, automatic checks, design style, app shell"]
  B --> G{"You approve the design,<br/>page foundations and flows?"}
  G -- "no: change and review again" --> B
  G -- "yes" --> C["Phase C · Build (PK-01 to PK-11)<br/>one package at a time, each through 8 stages and 7 gates"]
  C --> D["Phase D · Launch (PK-12)<br/>server, backup, monitoring, pilot companies"]
  D --> E["Phase E · Operate and grow<br/>nightly checks, fixes, one new package at a time"]
```

| Phase | What it is | When | Ends when |
| --- | --- | --- | --- |
| A Prepare | Decide, detail the plan files, set up tools and people | Before week 1, about one week | The start checklist in section B2 is ticked |
| B Foundation | Package PK-00 | Week 1 | You approve the design, and every push is checked automatically |
| C Build | Packages PK-01 to PK-11 | Weeks 2 to 15 | Every package has passed its seven gates |
| D Launch | Package PK-12 | Week 16 | A pilot company has used it for a week with no accounting error |
| E Operate | Running, fixing, extending | After week 16 | It does not end |

## B2. Phase A — Prepare

Nothing here is code. Skipping it is the most common reason a project like this is rebuilt halfway.

**Decisions to close**

- [x] Invoices: simplified invoices in.
- [x] The four company roles: owner, accountant, data entry, viewer.
- [x] The first market and its currencies: Palestine, with ILS, USD and JOD.
- [ ] The product name and domain (postponed to before PK-12; a temporary name is used until then).

**Plan files to finish.** Each is detailed with Claude, one at a time, in this order:

- [ ] Database: the 30 tables with columns, order of creation, and ER diagrams.
- [ ] Rules: the fixed rules and the validation rules.
- [ ] Screens: the 56 screens.
- [ ] Packages: the 13 packages with their stages and checks.
- [ ] UI prompts, adjusted to the 56 screens.
- [ ] Tests and automation.

**Tools and accounts**

- [ ] On your computer: PHP, Composer, Node.js, MySQL 8, Redis, Git.
- [ ] A private GitHub repository, with one folder each for `backend`, `frontend` and `docs`.
- [ ] The main branch protected in GitHub, set by hand (`docs/tests.md` section 9.4): a pull request with your approval before merging, the status check `checks` green (then `stack` and `e2e` as their jobs first report), the branch up to date, conversations resolved, no force push, no deletion, no direct push, administrators included.
- [ ] A small staging server. It is needed before the gates of package PK-02, because the walkthrough gate is done there, not on your computer. Until then the gates of PK-00 and PK-01 run on a production-like Docker Compose stack started in CI and in the session (owner's decision 2, `docs/decisions.md`).
- [ ] An email-sending service and an error-monitoring account.

**People**

- [ ] A certified accountant who agrees to review the chart of accounts in week 4, the entries in week 7 and the reports in week 14. Find this person now; the review is a gate, not a favour.
- [ ] One or two companies willing to be pilots in week 16, and to give you their opening balances.

**Working rules, fixed once**

| Rule | Value |
| --- | --- |
| Environments | Local (your computer), a production-like Docker Compose stack in CI and in the session (stands in for staging during PK-00 and PK-01), staging (deployed automatically from the main branch, needed before PK-02's gates), production (from PK-12) |
| Branch name | The package and step code, for example `PK-05-P3-03-posting-service` |
| Commit message | Starts with the step code |
| Merging | Only through a pull request with green checks, even working alone |
| Reference language | English files are the reference; Arabic files are for understanding |

## B3. Phase B — Foundation (PK-00, week 1)

In order:

1. Create the repository and the Laravel project, with MySQL and Redis.
2. Turn on the automatic checks: formatting, static analysis, tests on every push, a protected main branch, and the architecture test.
3. Run UI prompts 1, 2 and 3: the frontend project, the design style, and the app shell.
4. Run UI prompt 3B: the foundation of each page type and the flows as clickable wireframes.
5. **Approval gate.** You review the style guide, the page foundations and the flows. Changing them now costs minutes; later it costs a pass over every screen.
6. Run UI prompt 4: the 14 shared components.
7. Pass the seven gates for PK-00 and tag it.

## B4. Phase C — Build, one package at a time

```mermaid
flowchart TD
  S1["1 Define<br/>contract and acceptance examples"] --> S2["2 Database<br/>migrations, seeders"]
  S2 --> S3["3 Backend<br/>models, services, endpoints"]
  S3 --> S4["4 Frontend<br/>screens on the real API"]
  S4 --> S5["5 Security and data safety<br/>baseline SB-01 to SB-12"]
  S5 --> S6["6 Tests<br/>a test for every rule"]
  S6 --> S7{"7 Verify<br/>gates G1 to G7"}
  S7 -- "a gate fails" --> F["Fix it in the stage that owns it,<br/>and write a test for it"]
  F --> S7
  S7 -- "all seven pass" --> S8["8 Close<br/>tag, package record"]
  S8 --> N["Next package"]
```

**The seven gates:** G1 automated checks, G2 clean database, G3 company isolation, G4 roles, G5 walkthrough by hand, G6 the numbers, G7 no regression.

**Package order (decisions 89 to 92).** The next package no longer waits for the gates (7) and the close (8) of the one before: those queue in package order until the staging server and the accountant exist, and a close is complete with its record, while you place the tag and publish the production release. Which step starts after which is the "Needs" line of each step, summed up in section 1 of `docs/packages.md`.

**The order and the calendar**

| Week | Package | What exists at the end |
| --- | --- | --- |
| 1 | PK-00 Foundation and automation | An approved design and a project that checks itself |
| 2 | PK-01 Companies and sign-in | A company registers and signs in, isolated from others |
| 3 | PK-02 Users, roles, account security · PK-03 Settings, numbering, audit log | Users with roles; every change recorded |
| 4–5 | PK-04 Chart of accounts, currencies, fiscal periods | The accounting frame of a company |
| 5–7 | PK-05 Journal and posting engine | Entries post, the ledger is right |
| 8 | PK-06 Parties, taxes, cash accounts | Customers, suppliers, cash boxes and banks |
| 9–10 | PK-07 Invoices and returns | Invoices that post their own entries |
| 11–12 | PK-08 Vouchers and cheques | Money in and out, cheques followed to the end |
| 13–14 | PK-09 Reports and dashboard | The financial statements |
| 15 | PK-10 Subscriptions and platform owner · PK-11 Data import and export | You can sell it; a company can move in |
| 16 | PK-12 Production launch | Pilot companies working on it |

**The calendar re-planned at the measured pace (decision 1, 03/12/2026)**

The table above is the first plan. PK-00 and PK-01 (49 steps) were built in 5 working days, about 9.6 steps a working day. The 266 steps left are planned at a safer 8 a working day, five working days a week, week 1 being the week of 30/11/2026. The waits are not in the pace: the staging server (needed from PK-02's gates, decision 2), the accountant's three reviews and the pilot week. A week without the owner's answer moves every later row.

| Week | Package (steps) | Working days at 8 a day |
| --- | --- | --- |
| 1 | PK-00 (34), PK-01 (15): done | 5 measured |
| 2 | PK-02 (20) · PK-03 (19) | 2.5 · 2.5 |
| 3 | PK-04 (22), then the accountant's review of the chart | 3 |
| 3–4 | PK-05 (32), then the accountant's review of the entries | 4 |
| 4–5 | PK-06 (24) | 3 |
| 5 | PK-07 (29) | 3.5 |
| 6 | PK-08 (35) | 4.5 |
| 7 | PK-09 (26), then the accountant's review of the reports | 3.5 |
| 8 | PK-10 (23) · PK-11 (16) | 3 · 2 |
| 9–10 | PK-12 (20), then one week of pilot use | 2.5 + 5 |

Milestones at this pace: M1 end of week 2, M2 week 4, M3 week 6, M4 week 7, M5 week 10. The pace is measured again after every package and this table is updated if it moves by more than a week.

**Milestones**

| Milestone | End of week | What you can show |
| --- | --- | --- |
| M1 Foundation | 3 | A company registers, adds users with roles, and nothing leaks between companies |
| M2 The books | 7 | Manual entries, the ledger and a trial balance, signed off by the accountant |
| M3 Daily work | 12 | Invoices, vouchers and cheques, each posting its entry |
| M4 Statements | 14 | Income statement, balance sheet and tax report that tie together |
| M5 Launch | 16 | A pilot company running its real books |

## B5. The daily loop

Every build step, whatever its package, goes through the same small loop.

1. Pick the next step of the current package.
2. Open a branch named with its code.
3. Write the test first, and see it fail.
4. Write the code until the test passes.
5. Run the whole test suite locally.
6. Push. The automatic checks run.
7. Open a pull request and answer its three questions: which step, which rules it touches, which tests were added.
8. Merge when the checks are green. Staging updates by itself.
9. Tick the step in the plan.

**Working with the coding agent**

- One step per session. A session that does three steps is a session nobody reviewed.
- The project rules live in `CLAUDE.md` in the repository, so they apply to every session without repeating them.
- Give the agent the package section and the step, and ask for the tests before the code.
- Read the changes before merging. Refuse any change that writes to the journal tables outside `PostingService`, uses a float for money, or adds a model without company isolation. The architecture test catches these too.
- When the agent and the plan disagree, the plan wins, or the plan is changed first.

## B6. Who approves what

| What | Who | When |
| --- | --- | --- |
| Design style, page foundations, flows | You | End of PK-00 |
| The five pattern screens | You | Before the other screens copy them |
| Chart of accounts | Certified accountant | PK-04, week 4 |
| Automatic entries and the ledger | Certified accountant | PK-05, week 7 |
| Financial statements | Certified accountant | PK-09, week 14 |
| Each package | You, by its seven gates and its record | End of every package |
| Usability with real books | Pilot company | PK-12, week 16 |

## B7. What "done" means

| Level | Done when |
| --- | --- |
| A step | Its tests pass, the checks are green, the accounting invariants still hold, its code is in the commit, and the plan is updated if a table or rule changed |
| A screen | It works on the real backend, has loading, empty and error states, works on desktop and phone in Arabic, and contains no calculation |
| A package | Gates G1 to G7 pass, its own checks are ticked, and its record is filed |
| Version 1 | All 13 packages are done, a backup has been restored on a fresh server, the nightly check is clean for a week of pilot use, and the legal and pricing items are ready |

## B8. When something changes or breaks

**A change of mind** (a new field, a new screen, a different rule):

1. Write it in the plan first, with a new code. Never renumber.
2. Update the schema, the contract and the diagram it touches.
3. Then build it as a normal step.

**A bug:**

1. Write a test that fails because of it.
2. Fix it.
3. The test stays for ever, so the same bug cannot return.

**A failed gate:** go back to the stage that owns the problem, fix it there, and start the gates again from G1. Do not start the next package with a failed gate.

**Scope pressure** ("let us add stock while we are here"): it goes on the later list. Nothing new enters version 1 after Phase A without removing something else.

## B9. Phase D — Launch (PK-12, week 16)

- [ ] Production server, HTTPS only, database not reachable from the internet.
- [ ] Automated deployment from the main branch.
- [ ] Daily backup kept off the server, and one full restore onto a fresh server.
- [ ] Error monitoring and the nightly accounting check, each with a test alert received.
- [ ] Terms of use and privacy policy, reviewed by a lawyer.
- [ ] Prices and plans.
- [ ] An Arabic user guide and a support channel.
- [ ] Legal registration and a way to collect subscription fees.
- [ ] The full scenario run on a real company's data, with reports matching its books.
- [ ] One week of real use by a pilot company with no accounting error.

## B10. Phase E — Operate and grow

| Rhythm | What |
| --- | --- |
| Every night | The accounting check runs on every company and alerts on any difference |
| Every day | Look at the error monitor; a reported bug gets a failing test, then a fix |
| Every week | Confirm the backups exist; review what pilot users asked for |
| Every month | Restore a backup as a drill; update dependencies |
| Per new feature | One package at a time from the later list, through the same eight stages and seven gates |

## B11. The flows inside the program

These are what the users do. Every package's walkthrough gate follows them.

| Flow | Path |
| --- | --- |
| F1 Sign in | Login → two-factor code → dashboard |
| F2 New company setup | Register → company settings → chart of accounts → fiscal year → users → import opening balances |
| F3 Sale to cash | Sales invoice → approve → print → receipt voucher against the invoice → by cheque: deposit, then collect or bounce |
| F4 Purchase to payment | Purchase invoice → approve → payment voucher |
| F5 Return | Open the invoice → return form → approve |
| F6 Accounting and month end | Journal entry → post → general ledger → trial balance → lock the period |

**The life of each document**

| Document | Its states |
| --- | --- |
| Journal entry | Draft → posted → reversed (by a new entry; a posted entry is never edited) |
| Invoice | Draft → approved → partially paid → paid; or cancelled by a return |
| Voucher | Draft → posted; undone only by a reversing voucher |
| Cheque | In hand → deposited → collected, or bounced |
| Fiscal period | Open → locked |
| Fiscal year | Open → closed |
| Subscription | Trial → active → expired (read-only) → suspended |

## B12. Which file is used when

| File | Used in |
| --- | --- |
| `accounting-saas.md` (this file) | Phase A, whenever scope is questioned, and every day |
| Database, with table order and ER diagrams | Stage 2 of every package |
| Rules and validations | Stages 3, 5 and 6 |
| Screens | Stages 1 and 4 |
| Packages | The start and the end of every package |
| UI prompts | PK-00, and stage 4 of every package |
| Tests and automation | PK-00, and stage 6 of every package |

## B13. Your first ten actions

1. Close the four open decisions.
2. Detail the database file with Claude.
3. Detail the rules, the screens and the packages.
4. Agree with a certified accountant on the three review dates.
5. Install the tools on your computer.
6. Create the private repository with its three folders.
7. Put the plan files in `docs/` and the project rules in `CLAUDE.md`.
8. Rent the staging server.
9. Start PK-00 with step one: the Laravel project and the automatic checks.
10. Run UI prompts 1 to 3B and review the design.

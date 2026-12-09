# Look-ahead: what PK-05 to PK-12 need from outside the code

Base: `claude/epic-goodall-vxb26a` at `30c6c74`. Report only. This file lists everything the remaining steps need that only the owner can get: people, accounts, servers, texts and choices. For each one it gives the earliest step that needs it and the gates that wait on it.

The dates follow the re-planned calendar of `docs/accounting-saas.md` (section A9: 8 steps a working day, week 1 = the week of 30/11/2026). They hold only if each item is ready on time. Today is 09/12/2026, in week 2.

| Week | Dates | Package at that pace |
| --- | --- | --- |
| 3 | 14–18/12/2026 | PK-04 ends; accountant's chart review |
| 3–4 | 14–25/12/2026 | PK-05; accountant's entry review at the end |
| 4–6 | 21/12/2026–08/01/2027 | PK-06, PK-07, PK-08 |
| 7 | 11–15/01/2027 | PK-09; accountant's statement review |
| 8 | 18–22/01/2027 | PK-10, PK-11 |
| 9–10 | 25/01–05/02/2027 | PK-12 |
| 11 | 08–12/02/2027 | Pilot week (it starts again after any accounting error) |

## 1. Needed now

### 1.1 The staging server (overdue)

- **Earliest step:** already overdue. It is needed by:
  - `PK-02-P7-01` (decision 2);
  - `PK-04-P6-03`, because the accountant receives the chart exported from staging (`PK-04.md:279`).
- **Gates waiting on it:**
  - `PK-02-P7-01`, `PK-02-P8-01`, `PK-03-P7-01`, `PK-03-P8-01` (decisions 63 and 79);
  - `PK-04-P7-01`, and every package's P7 after it (gate G5 walks the running app on staging; G7 runs there).
- **Spec:**
  - 2 vCPU, 4 GB RAM, 80 GB SSD, Ubuntu 24.04;
  - the pieces of `deploy/staging/README.md`.
- **The README misses three things** (question Q-12-01 of [questions.md](questions.md)):
  - Chromium for the PDFs, started in its own sandbox (decisions 80 and 84);
  - the scheduler, for the nightly `books:check`, PK-10's hourly expiry and PK-11's daily prune;
  - the same process manager as production.
- **What the owner does:**
  1. Rent the machine.
  2. Point a host name at it.
  3. Set the four repository secrets of the README (`STAGING_HOST`, `STAGING_USER`, `STAGING_SSH_KEY`, `STAGING_KNOWN_HOSTS`).
  4. Write its `.env` by hand.
- Renting production at the same time, from the same provider, saves a second choice later (section 3).

### 1.2 The certified accountant, and three dates

The accountant must be named now. The first review is due this week or next.

| Review | Step | Week (dates) | What the accountant receives | What the accountant answers or signs |
| --- | --- | --- | --- | --- |
| Chart of accounts | `PK-04-P6-03` | 3–4 (by 18/12/2026) | The seeded chart as PDF and Excel from staging (52 accounts, the 11 system accounts, the empty bank group `1110`), the glossary C9, PK-04's section-7 points | Each account kept or changed. Signs `docs/reviews/PK-04-chart.md`. |
| Automatic entries and the ledger (milestone M2) | `PK-05-P6-07` | 4 (by 25/12/2026) | See the list below | Each entry and each point. Signs `docs/reviews/PK-05-entries.md`, which is also the test source of `PK-07-P6-01` and `PK-08-P6-01`. |
| Financial statements (milestone M4) | `PK-09-P6-06` | 7 (by 15/01/2027) | See the list below | Each point. Signs `docs/reviews/PK-09-statements.md`. |

**For the entries review (`PK-05-P6-07`):**

- Rules section 4 entry by entry, with the worked examples.
- The Arabic error texts of rules section 6.
- The working defaults of decisions 26 to 44.
- The tree balances, the ledger and `books:check` (decision 25).
- Q-05-06: a reversal skips the active checks.
- Q-05-09: the order of year closes.
- Q-07-03: returns that take the rest of a line.
- Q-07-04: a return keeps the original's tax rate.
- Q-07-05: no system account on an invoice line.
- Q-07-09: the shekel VAT on a foreign invoice, and the printed credit note.
- Q-08-03 and Q-08-04: allocation and cheque dates.
- Q-11-01 and Q-11-02: cheques on hand and moving in during the year. These are better asked early, before PK-11.

**For the statements review (`PK-09-P6-06`):**

- The Palestinian VAT return boxes (decision 42):
  - exempt and zero-rated sales apart;
  - clearance invoices (مقاصة) with Israel;
  - imports;
  - input tax on capital goods;
  - monthly or two-monthly filing.
- The word for a negative net VAT (Q-09-06).
- Cost of sales and gross profit, missing from the income statement.
- Current and non-current groups.
- A bank overdraft on the balance sheet.
- The unclosed-profit line.
- The definitions of the four dashboard figures (Q-09-07).

Asking the VAT points before `PK-09-P3-06` (week 7) avoids rebuilding the tax report.

### 1.3 A person to place tags

- **Earliest step:** `PK-04-P8-01`, then every `P8-01`, then production releases (`PK-12-P3-03`).
- **Gates waiting on it:** none; the next package's P1 waits on the P8.
- **Why:** cloud sessions cannot push tags. The proxy refuses them (`docs/progress.md`, seed entry). `pk-00` is still waiting.
- **What the owner does:** place the tags by hand, or accept the changed rule of Q-X-02 in [questions.md](questions.md).

### 1.4 A standing answer on the package order

- **Earliest step:** `PK-05-P1-01`.
- **What it unblocks:** the chain past PK-04's screens. This is a decision, not a purchase: Q-X-01 of [questions.md](questions.md). The owner, or the managing session under the delegation, decides once whether each package may start before the gates of the one before it, as decisions 63 and 79 did for PK-03 and PK-04.

## 2. Needed during PK-05 to PK-10 (weeks 3 to 8)

| Need | Earliest step | Gates waiting | Note |
| --- | --- | --- | --- |
| Owner's approval of the pattern screens | `PK-05-P4-02` to `PK-05-P4-06` (S2-06, S2-07, S2-09) | none | The journal form and the ledger set the look of every document and report after them. |
| The Palestinian tax rules for a printed tax invoice and a credit note: required fields, numbering, whether invoice software must be registered | `PK-07-P3-05` (week 5, about 31/12/2026) | `PK-07-P7-01` | Through the accountant or a tax adviser. Government e-invoicing stays out of version 1 (`docs/accounting-saas.md:63`); the owner confirms that. |
| Whether attachments are scanned for viruses, and a storage quota per company | `PK-07-P3-07` | none | Version 1 can go without both (Q-07-08). A scanner (ClamAV) would then be added to staging and production. |
| Real plans and prices | `PK-10-P2-01` (week 8, about 18/01/2027) | `PK-12-P6-01`, G4 and G5 of PK-12 | Codes, Arabic names, monthly and yearly prices, billing currency (USD only?), VAT included or not, user and branch limits, trial days, the plan a new company gets. The example plan allows 1 branch and 2 users, which blocks the scenario and the pilot (Q-12-10). |
| Platform contact and payment details | `PK-10-P3-04` | none | The contact email and phone shown on S5-01, bank or transfer instructions for renewals, and the platform owner's own email for `platform:owner`. |
| Platform owner's two-factor, and a reminder before expiry | `PK-10-P3-01`, `PK-10-P3-05` | none | Two choices: Q-10-04 and Q-10-10. |
| A mail provider able to send for real | Already needed by staging (verification and reset links); `PK-10` G5 (renewal mail) | G5 of PK-10, `PK-12-P3-08` | A transactional sending service, with SPF, DKIM and DMARC on the domain (Q-12-04). Until there is a domain, the provider's test domain on staging. |

## 3. Needed for PK-11 and PK-12 (weeks 8 to 11)

| Need | Earliest step | Gates or steps waiting | Note |
| --- | --- | --- | --- |
| Product name and domain | `PK-12-P1-01` (week 9, about 25/01/2027); staging's host name and the mail sender sooner | `PK-12-P3-01` (TLS), `PK-12-P4-01` | Decide by mid-January. Serve the app on `app.<domain>` (Q-12-02). A logo or favicon too. |
| Hosting provider and data region | `PK-12-P1-01` | `PK-12-P2-02` to `PK-12-P8-01` | Decision 2 leaves this to the owner. Recommended: an EU VPS provider with hourly billing and an API, with a lawyer's view on where data may be kept (Q-12-03). |
| Production server | `PK-12-P3-01` | `PK-12-P3-02` to `PK-12-P7-01` | Spec below. |
| Temporary servers for the restore drill | `PK-12-P3-06`, G2 of PK-12 | G2, G5 step 10 | Same size as production, billed by the hour, deleted after. |
| Off-site backup storage | `PK-12-P3-05` | `PK-12-P3-06`, G2 | S3-compatible at another provider. Credentials that can write but not delete. Keep 30 daily and 12 monthly. |
| Backup key pair, and how much data may be lost | `PK-12-P3-05` | `PK-12-P3-06` | An `age` or `gpg` key pair. The private half stays with the owner, off the server. The owner also accepts losing up to 24 hours, or asks for hourly log shipping (Q-12-05). |
| Error-monitoring account with cron checks | `PK-12-P1-01` (choice); `PK-12-P3-04`, `P3-07` (use) | `PK-12-P3-07`, `P3-08` | Sentry (EU region) or a self-hosted GlitchTip, with personal data off; or a heartbeat service. Alerts to the owner's phone and email. |
| GitHub production secrets and a protected environment | `PK-12-P3-03` | none | The deploy key and the server's host key, as for staging. |
| Lawyer: terms of use, privacy policy, refund and cancellation, what happens to a leaving company's data, a pilot agreement | Draft texts by `PK-12-P4-01`; reviewed texts by `PK-12-P6-02` (real data) and `P6-03` | `PK-12-P6-03`, `PK-12-P7-01` (version 1 "done") | Sessions write marked drafts; the lawyer writes or approves the final texts (Q-12-13). These can start today. |
| Business registration, VAT registration, a bank account or other way to collect fees, and a tax invoice for each fee | `PK-12-P6-03` | `PK-12-P7-01` | The program issues no invoice for its own fees. These can start today. |
| Support channel: a mailbox on the domain, a messaging number, hours, who answers | `PK-12-P4-02` | none | Shown on S5-01 and in the guide. |
| Minimum browsers | `PK-12-P4-02` (the guide) | none | Proposed: Chrome and Edge 106, Firefox 116, Safari 15.4 (`docs/ar/packages-PK-00.md:135`). The owner confirms. |
| One or two pilot companies | Their opening balances by `PK-11` (to test the template); the company at `PK-12-P6-02` | `PK-12-P6-02`, `PK-12-P6-04`, G3 and G4 of PK-12 | What each pilot gives: four users, a past month of documents (Q-12-12), its own accountant to compare the reports, a signed pilot and data agreement. |
| A week of calendar time for the pilot | `PK-12-P6-04` | `PK-12-P7-01` | Any accounting error restarts the week. |

## 4. Nothing to buy

**Fonts.** No purchase or licence step is needed:

- the frontend uses IBM Plex and Noto through `@fontsource` (`frontend/package.json:18-23`);
- the PDFs embed IBM Plex Sans Arabic (`backend/resources/fonts/OFL.txt`);
- the stack image adds `font-noto-arabic`.

All of these are under the SIL Open Font License, which allows commercial use and embedding.

**Libraries.** Recharts (decision 17) and the existing PHP and npm packages are open source. The plan adds no paid service besides those listed above.

## 5. Recommended production server (one machine, version 1)

- 4 vCPU, 8 GB RAM, 160 GB NVMe SSD, 2–4 GB swap, Ubuntu 24.04 LTS.
- **Memory at peak**, about 6 GB:

  | Piece | Memory |
  | --- | --- |
  | MySQL 8, InnoDB buffer pool | about 2–2.5 GB |
  | PHP 8.3-FPM, about 10 workers | 64–128 MB each |
  | 2 queue workers (the full export of PK-11) | up to 512 MB each |
  | Redis, with persistence on and a password | 256 MB at most |
  | Chromium | 200–300 MB per print, at most about 4 at once |
  | nginx and the scheduler | small |

- **Disk:**
  - the database (about 1 GB at 200,000 journal lines);
  - attachments (up to 10 × 5 MB per document);
  - 7 days of export ZIPs;
  - 7 days of binary logs;
  - one local dump.

  Alert at 80%.
- **Outbound access:**
  - Let's Encrypt;
  - the mail provider;
  - the error monitor;
  - the backup store;
  - `api.pwnedpasswords.com` (SB-07's leaked-password check in production).
- **Staging:** 2 vCPU, 4 GB RAM, 80 GB SSD, the same pieces.

## 6. Which gates wait on what

| Gate | Waits for |
| --- | --- |
| `PK-02-P7-01`, `PK-02-P8-01` | Staging server; tag `pk-02` |
| `PK-03-P7-01`, `PK-03-P8-01` | The PK-02 gates; staging; tag `pk-03` |
| `PK-04-P6-03` | Accountant; staging (the chart export) |
| `PK-04-P7-01`, `PK-04-P8-01` | The PK-03 gates; staging; tag `pk-04` |
| `PK-05-P6-07` | Accountant (entries) |
| `PK-05-P7-01` … `PK-11-P7-01` | Staging, with Chromium and the scheduler for PK-05, PK-10 and PK-11 |
| `PK-05-P8-01` … `PK-11-P8-01` | A tag each |
| `PK-07-P7-01` | The tax-invoice rules (Q-07-09) |
| `PK-09-P6-06` | Accountant (statements) |
| `PK-10-P7-01` | A real mail provider (G5 renewal mail); the plans |
| `PK-12-P1-01` | Product name, hosting provider |
| `PK-12-P3-01` … `PK-12-P3-07` | Production server, domain, backup store and key, monitoring account, GitHub secrets |
| `PK-12-P4-01`, `PK-12-P4-02` | Draft legal texts, support channel, minimum browsers |
| `PK-12-P6-01` | Production; real plans |
| `PK-12-P6-02`, `PK-12-P6-04` | Pilot company; pilot agreement; a week |
| `PK-12-P6-03` | Lawyer, registrations, bank, prices |
| `PK-12-P7-01`, `PK-12-P8-01` | All of the above; tags `pk-12` and `v1.0.0` |

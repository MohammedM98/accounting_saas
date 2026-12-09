# Look-ahead: dependencies of PK-05 to PK-12

Base: `claude/epic-goodall-vxb26a` at `30c6c74`. Report only: no plan or code file was changed. The step list and each step's `Files:` and `Needs:` lines were read with a script from `docs/packages/PK-05.md` to `PK-12.md` (205 steps); PK-04 has 7 steps left (`PK-04-P4-04` to `PK-04-P8-01`).

## 1. The chain as the plan writes it

Every step's `Needs:` names exactly one step: the one before it. The chain has no branch at all:

```
PK-04-P4-04 → P5-01 → P6-01 → P6-02 → P6-03 (accountant) → P7-01 (gates, staging) → P8-01 (tag)
  → PK-05-P1-01 … PK-05-P6-07 (accountant, week 7) → P7-01 (gates) → P8-01 (tag)
  → PK-06-P1-01 … P8-01 → PK-07 … → PK-08 … → PK-09 … P6-06 (accountant, week 14) → P7-01 → P8-01
  → PK-10 … → PK-11 … → PK-12-P1-01 … PK-12-P8-01
```

| Package | Steps | P1 | P2 database | P3 backend | P4 screens | P5 security walk | P6 tests and reviews | P7 gates | P8 tag |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| PK-05 | 32 | 1 | 2 | 12 | 7 | 1 | 7 | 1 | 1 |
| PK-06 | 24 | 1 | 3 | 8 | 5 | 1 | 4 | 1 | 1 |
| PK-07 | 29 | 1 | 2 | 8 | 9 | 1 | 6 | 1 | 1 |
| PK-08 | 35 | 1 | 2 | 12 | 10 | 1 | 7 | 1 | 1 |
| PK-09 | 26 | 1 | 1 | 7 | 8 | 1 | 6 | 1 | 1 |
| PK-10 | 23 | 1 | 1 | 8 | 5 | 1 | 5 | 1 | 1 |
| PK-11 | 16 | 1 | 1 | 5 | 2 | 1 | 4 | 1 | 1 |
| PK-12 | 20 | 1 | 2 | 8 | 2 | 1 | 4 | 1 | 1 |

Each package's first step needs the last step of the package before (`PK-05-P1-01` needs `PK-04-P8-01`, `PK-06-P1-01` needs `PK-05-P8-01`, and so on). So the critical path is the whole list: 212 steps, about 26.5 working days at the planned 8 a day (plan section A9), plus every external wait on it.

## 2. Where the chain stops for something outside the code

The chain as written cannot pass these steps without the owner. Each P7 runs the seven gates on the real staging server (decision 2), and each P8 places a tag, which a cloud session cannot push (seed entry of `docs/progress.md`: "the proxy refuses tag pushes and the refs API").

| Step | Waits for | Then blocks |
| --- | --- | --- |
| `PK-04-P6-03` | The certified accountant's review of the chart (exported from staging) | `PK-04-P7-01` and the whole chain |
| `PK-04-P7-01` | The staging server; and `PK-02-P7-01`, `PK-02-P8-01`, `PK-03-P7-01`, `PK-03-P8-01` first (decisions 63, 79) | `PK-04-P8-01`, then `PK-05-P1-01` |
| `PK-05-P6-07` | The accountant's review of the automatic entries and the ledger (week 7, milestone M2) | `PK-05-P7-01`; also `PK-07-P6-01` and `PK-08-P6-01`, which test the entries "as the accountant signed it in `docs/reviews/PK-05-entries.md`" |
| `PK-05-P7-01` to `PK-11-P7-01` | The staging server (gate G5 walks the running app there) | Each package's P8, then the next package's P1 |
| Every `P8-01` | A person who can push a tag (`pk-05` … `pk-11`, `pk-12`, `v1.0.0`) | The next package's P1 |
| `PK-09-P6-06` | The accountant's review of the statements (week 14, milestone M4) | `PK-09-P7-01` |
| `PK-12-P1-01` | The product name (and domain) | The whole of PK-12 |
| `PK-12-P2-02`, `PK-12-P3-01` to `PK-12-P3-07` | The production hosting provider and server (decision 2: "`PK-12-P1-01` waits for the owner's choice"), an off-site backup store with an encryption key the owner keeps, an error-monitoring account, the mail provider | `PK-12-P5-01` and later |
| `PK-12-P3-03` | Production deploys from a tag `v*`: the tag again | Every production release |
| `PK-12-P4-01` | The product name, domain, the terms of use and privacy policy texts | `PK-12-P4-02` |
| `PK-12-P4-02` | The support email address and messaging number; screenshots from staging | `PK-12-P5-01` |
| `PK-12-P6-02`, `PK-12-P6-04` | A pilot company with its opening balances, its own accountant and one month of documents; then seven days of real use | `PK-12-P7-01` |
| `PK-12-P6-03` | A lawyer's review of the legal texts, the business's legal registration, the bank account and the way to collect fees, the prices and plans | `PK-12-P7-01` |

Steps blocked **only** by an external need (the code they need already exists by the time they come): `PK-04-P6-03`, every `P7-01` (staging), every `P8-01` (tag), `PK-05-P6-07`, `PK-09-P6-06`, `PK-12-P1-01` (name), `PK-12-P3-01`, `PK-12-P3-05`, `PK-12-P3-06`, `PK-12-P3-07` (server, backup store, monitoring account), `PK-12-P4-01`, `PK-12-P4-02`, `PK-12-P6-02` to `PK-12-P6-04`.

Today (09/12/2026) none of these is available: no staging server, no accountant named, no tag pushed since `pk-00`. Without a rule like decisions 63 and 79 for PK-04 and later, the next stop is `PK-05-P1-01` (it needs `PK-04-P8-01`). This is question Q-X-01 of [questions.md](questions.md).

## 3. Shared files: what really forces the order

Counted over the `Files:` lines of the 205 steps (`docs/packages/PK-nn.md`, `docs/ar/…` and `docs/progress.md` are written by almost every step and left out):

| File | Steps that write it |
| --- | --- |
| `frontend/src/locales/ar.json` | 47 (every screen step from `PK-05-P4-01` to `PK-12-P4-01`) |
| `backend/app/Modules/Accounting/Console/AccountingProbe.php` | 8 (`PK-05-P6-03`, `PK-06-P6-01`, `PK-07-P6-03`, `PK-08-P6-02` to `P6-04`, `PK-10-P6-02`, `PK-11-P6-01`) |
| `backend/tests/Support/IsolationMap.php`, `AbilityMap.php`, `backend/tests/Rules/R09Test.php` | 7 each (the "isolation, role, history and money rows" step of each package, P6) |
| `backend/tests/Feature/Security/*` | 7 (each package's P5 walk) |
| `backend/app/Modules/Accounting/Services/PostingService.php` | 6 (`PK-05-P3-02` to `P3-04`, `PK-06-P3-07`, `PK-07-P3-07`, `PK-12-P2-01`) |
| `backend/tests/Rules/R12Test.php` | 6 |
| `backend/tests/Rules/R04Test.php` | 6 (`PK-05-P3-11`, `P6-04`, `PK-07-P3-04`, `P6-02`, `PK-08-P3-04`, `P6-02`) |
| `backend/app/Modules/Accounting/Console/BooksCheck.php` | 4 (`PK-05-P3-12`, `PK-06-P3-08`, `PK-08-P3-12`, `PK-12-P3-08`) |
| `backend/routes/console.php` | 4 (`PK-05-P3-12`, `PK-10-P3-01`, `PK-11-P3-05`, `PK-12-P3-04`) |
| `backend/app/Modules/Trade/Services/InvoiceService.php` | 4 (inside PK-07) |
| `backend/config/posting_checks.php`, `period_drafts.php`, `numbered_documents.php`, `lang/ar/export.php`, `JournalEntryResource.php` | 3 each, across PK-05 to PK-08 |

Package overlap of code files (docs and `ar.json` left out): PK-05/PK-06 share 28 files, PK-07/PK-08 24, PK-05/PK-07 16, PK-05/PK-08 15. PK-09, PK-10, PK-11 and PK-12 share 1 to 9 files with any other package, almost all of them the P5/P6 test maps above.

## 4. What could run in parallel if the owner allowed it

The rule today is one step per session in order (`CLAUDE.md`). The lanes below share no code file with the lane they run beside, except `frontend/src/locales/ar.json` (an append of new keys, which git merges unless two steps add keys at the same place) and the bookkeeping files. Each still needs a `Needs:` change in the package file, made first in its own commit (`CLAUDE.md`: the plan wins, or is changed first).

### Lane A: the screens of package N beside the backend of package N+1

Checked for every pair from PK-05/PK-06 to PK-10/PK-11: the `Files:` of package N's P4 steps and of package N+1's P2 and P3 steps have **no file in common**. The screens (P4) write only `frontend/src/features/…`, `frontend/src/components/shared/…` and `ar.json`; the next backend writes only `backend/…`.

| While this runs | This could run | Files of the second lane |
| --- | --- | --- |
| `PK-05-P4-01` to `PK-05-P4-07` (S2-05 to S2-09) | `PK-06-P2-01` to `PK-06-P3-08` | `backend/app/Modules/Trade/…`, `backend/app/Modules/Accounting/{Models/Tax,Services/TaxService,Support/ControlAccounts,Queries/AccountTree}.php`, `config/registration.php`, `config/posting_checks.php`, `BooksCheck.php`, migrations |
| `PK-06-P4-01` to `PK-06-P4-05` | `PK-07-P2-01` to `PK-07-P3-08` | `backend/app/Modules/Trade/{Services/Invoice*,…}`, `PostingService.php` (P3-07), attachments |
| `PK-07-P4-01` to `PK-07-P4-09` | `PK-08-P2-01` to `PK-08-P3-12` | `backend/app/Modules/Trade/{Services/Voucher*,Cheque*,…}`, statement and aging queries |
| `PK-08-P4-01` to `PK-08-P4-10` | `PK-09-P2-01` to `PK-09-P3-07` | `backend/app/Modules/Reports/…` |

What it costs: the next package's P1 step "confirms the contract against PK-N's code" before PK-N's own walk (P5), rule tests (P6) and gates (P7) have run. A bug those find in PK-N's backend is then fixed while PK-N+1 is building on it, and PK-N's fix may touch the files PK-N+1 is changing (for PK-05/PK-06 that is likely: 28 shared files). Safe form: lane A only covers P2 and P3 of N+1; N's P5 to P8 still run before N+1's P4. Gain: the length of the shorter lane per package, about 5 to 10 steps each, 1 to 1.5 working days per package.

### Lane B: PK-10's build beside PK-05 to PK-09

PK-10 (subscriptions, plan limits, read-only company, the platform owner's screens) builds on PK-01 to PK-03 (registration, users, branches, middleware), not on the books. Its P2, P3 and P4 steps share with PK-05 to PK-09 only:

| PK-10 step | Shared file | Other step |
| --- | --- | --- |
| `PK-10-P3-01` | `backend/config/registration.php` | `PK-06-P2-01` (adds `DefaultTaxes`) |
| `PK-10-P3-01` | `backend/routes/console.php` | `PK-05-P3-12` (`books:check`), `PK-11-P3-05` |
| `PK-10-P3-02` | `backend/config/read_only_exempt.php` | `PK-11-P3-05` |
| `PK-10-P3-04` | `backend/app/Providers/RateLimitServiceProvider.php` | `PK-11-P3-02`, `PK-11-P3-05` |

Its files: `backend/app/Modules/Platform/…` (new), `backend/app/Support/PlanLimits.php`, `backend/app/Modules/Core/Http/Resources/MeResource.php`, `backend/bootstrap/app.php`, `backend/lang/ar/errors.php`, `frontend/src/features/subscription/…`, `frontend/src/features/platform/…`, `frontend/src/app/layout/AppShell.tsx`, `frontend/src/lib/api.ts`.

What must stay late: `PK-10-P1-01` (confirm against PK-09's code) becomes "against PK-04's code"; `PK-10-P5-01` and `PK-10-P6-01` to `P6-05` stay after PK-09, because V-33 ("a read-only company writes nothing") is tested "from every door", which means every write route of PK-05 to PK-09, and the P6 maps are shared with every package. The middleware of `PK-10-P3-02` must then cover routes that do not exist yet; a route added later is covered only if the middleware sits on the whole company route group, which is the safe way to build it anyway. Gain: about 14 steps (P2 to P4, nearly 2 working days) off the critical path.

### Lane C: PK-12's server work beside the packages

Once the owner has chosen the provider (decision 2) and rented the production server, these PK-12 steps share no file with PK-05 to PK-11 apart from the ones named:

| Step | Files | Shares with |
| --- | --- | --- |
| `PK-12-P2-02` Database users | `scripts/db-users.sql`, `scripts/mysql-production.cnf`, `backend/config/database.php`, `backend/tests/Feature/Security/DatabaseUserTest.php` | (`config/database.php` also by `PK-12-P2-01`) |
| `PK-12-P3-01` The production server | `scripts/provision.sh`, `scripts/server-check.sh`, `deploy/nginx.conf`, `deploy/supervisor.conf` | none |
| `PK-12-P3-02` PDF and Excel tools | `scripts/provision.sh`, `backend/app/Console/Commands/AppSmoke.php`, `backend/config/export.php` | none |
| `PK-12-P3-03` Deployment | `.github/workflows/deploy.yml`, `scripts/deploy.sh`, `scripts/rollback.sh` | none |
| `PK-12-P3-05` Daily backup | `scripts/backup.sh`, `deploy/backup.env.example` | none |
| `PK-12-P3-06` Restore drill | `scripts/restore-drill.sh`, `docs/operations/restore.md` | none |
| `PK-12-P3-07` Error monitoring | `backend/app/Support/Monitoring/ErrorReporter.php`, `backend/bootstrap/app.php`, `frontend/src/lib/monitoring.ts` | `bootstrap/app.php` with `PK-10-P3-02` |

They form their own chain (`P2-02 → P3-01 → P3-02 → P3-03 → P3-05 → P3-06 → P3-07`) and must stay out of these lanes: `PK-12-P2-01` (the journal triggers) changes `PostingService.php` and needs every writer of the journal to exist, so it waits for `PK-08-P8-01`; `PK-12-P3-04` (queue workers and the scheduler) needs the scheduled jobs of PK-10 and PK-11; `PK-12-P3-08` (the `books:check` alert) changes `BooksCheck.php` after its last change in `PK-08-P3-12`. What it costs: a production server paid for weeks earlier. Gain: 7 steps and, more important, the restore drill and the monitoring done before the pilot week, not squeezed into it. The same server work done early would also give the staging server the gates wait for (section 2), if the owner rents two machines at once.

### Lane D: the plan questions

Most of the questions in [questions.md](questions.md) marked SESSION can be answered in one plan-only step per package, before its P1, in parallel with the package before it (it writes only `docs/decisions.md`, `docs/packages/PK-nn.md`, `docs/screens/…`, `docs/rules.md`). That would remove most numbered decisions taken in the middle of a build step.

### What cannot be parallel

- PK-05 to PK-08 among themselves beyond lane A: each builds on the last one's `PostingService`, control accounts, partners and documents, and they share 11 to 28 files.
- Each package's P5 and P6: they write the shared test maps (`IsolationMap`, `AbilityMap`, `R09Test`, `R12Test`, `AccountingProbe`), and "from every door" means every door that exists.
- PK-11 after PK-10: the full export (`PK-11-P3-04`) lists every table, PK-10's included, and the import posts through the finished `PostingService`.
- PK-09 after PK-08: every report reads the booked lines of all documents, and `PK-09-P6-01` checks them against the whole hand-calculated scenario.

## 5. The critical path with the waits

At 8 steps a working day, with the waits of section 2 in order:

1. Now: PK-04 to `PK-04-P6-02` (4 steps). Then the accountant's chart review and the staging server, or a decision like 79 that lets PK-05 start.
2. PK-05 (31 steps without the review), then the accountant's entry review (`PK-05-P6-07`). Its answers feed `PK-07-P6-01` and `PK-08-P6-01`.
3. PK-06, PK-07, PK-08 (88 steps).
4. PK-09 (25 steps), then the accountant's statement review (`PK-09-P6-06`).
5. PK-10, PK-11 (39 steps; 14 fewer with lane B).
6. PK-12 (20 steps; 7 fewer with lane C), then the pilot week, which restarts on any accounting error.

With lanes A, B and C together, about 45 to 55 of the 212 steps leave the critical path (roughly 6 working days at 8 a day). The waits outside the code (staging, three accountant reviews, tags, pilot week) are longer than that, so the first thing that shortens the project is the staging server and the accountant's dates, not parallel sessions.

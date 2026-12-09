# Steps

The whole project as an ordered list. One step is one session. A step starts only when the steps it needs are ticked, and it is ticked only after its test and its review (see `CLAUDE.md`, "Closing a step").

To start a step, open a new session on this repository and send:

> Do step `ST-02` from `docs/steps.md`.

Every new session runs on the model Opus 5.5 at medium effort (owner's rule, 29 November 2026).

Each planning step has a brief in `docs/briefs/` that holds everything the session needs: what to read, the exact format, the content required, the decisions already made, the pitfalls, the test and the review. The session follows its brief. `docs/conventions.md` applies to every step.

## Phase 0 — Setup (done)

- [x] `ST-00` Repository folders, the plan with its four decisions closed, project rules in `CLAUDE.md`, conventions, briefs, the project skills in `.claude/skills/`, the test command `scripts/check.sh`, and MySQL 8 + Redis for cloud sessions (`scripts/dev-services.sh`).

## Phase A — Plan files (no code)

Each step writes reference files in English in `docs/` and a short Arabic summary in `docs/ar/`.

| Step | Writes | Brief | Needs |
| --- | --- | --- | --- |
| `ST-01` | Database: `docs/database.md` | [ST-01](briefs/ST-01.md) | — |
| `ST-02` | Rules: `docs/rules.md` | [ST-02](briefs/ST-02.md) | ST-01 |
| `ST-03a` | Screens S1 and S2: `docs/screens/S1.md`, `S2.md` | [ST-03](briefs/ST-03.md) | ST-02 |
| `ST-03b` | Screens S3: `docs/screens/S3.md` | [ST-03](briefs/ST-03.md) | ST-03a |
| `ST-03c` | Screens S4 and S5, and the index `docs/screens.md` | [ST-03](briefs/ST-03.md) | ST-03b |
| `ST-04a` | Packages PK-00 to PK-03: `docs/packages/PK-nn.md` | [ST-04](briefs/ST-04.md) | ST-03c |
| `ST-04b` | Packages PK-04 and PK-05 | [ST-04](briefs/ST-04.md) | ST-04a |
| `ST-04c` | Packages PK-06 to PK-08 | [ST-04](briefs/ST-04.md) | ST-04b |
| `ST-04d` | Packages PK-09 to PK-12, and the index `docs/packages.md` | [ST-04](briefs/ST-04.md) | ST-04c |
| `ST-05` | UI prompts: `docs/ui-prompts.md` | [ST-05](briefs/ST-05.md) | ST-04d |
| `ST-06` | Tests, automation and the scenario: `docs/tests.md`, `docs/scenario.xlsx`, `docs/scenario.json` | [ST-06](briefs/ST-06.md) | ST-04d |
| `ST-07` | Consistency review of the whole plan: `docs/plan-review.md` | [ST-07](briefs/ST-07.md) | ST-05, ST-06 |
| `ST-08` | Plan page for the owner | [ST-08](briefs/ST-08.md) | ST-07 |
| `ST-09` | Apply the owner's decisions to the plan files | [decisions](decisions.md) | ST-08 |

- [x] `ST-01`
- [x] `ST-02`
- [x] `ST-03a`
- [x] `ST-03b`
- [x] `ST-03c`
- [x] `ST-04a`
- [x] `ST-04b`
- [x] `ST-04c`
- [x] `ST-04d`
- [x] `ST-05`
- [x] `ST-06`
- [x] `ST-07`
- [x] `ST-08`
- [x] `ST-09`

**Owner's gate after Phase A:** the owner reads the Arabic summaries, answers the open points collected in `docs/ar/plan-review.md`, and approves the plan. Nothing in Phase B starts before that.

## Phase B onwards — Build

The build steps are the coded steps of `docs/packages/PK-nn.md` (written in `ST-04`), in package order; a step starts when the steps its "Needs" line names are ticked, so some steps of two packages run side by side (decisions 89, 91 and 92; section 1 of `docs/packages.md`). Each one is a session:

> Do step `PK-00-P2-01` from `docs/packages/PK-00.md`.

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

A package closes with its `P7` step (the seven gates, `/security-review`, `ponytail-audit`) and its `P8` step (tag and record).

## What the owner does, in parallel

- [ ] Agree with a certified accountant on three reviews: week 4 (chart of accounts), week 7 (entries), week 14 (reports).
- [ ] Find one or two pilot companies for week 16, with their opening balances.
- [ ] Install on your computer: PHP, Composer, Node.js, MySQL 8, Redis, Git.
- [ ] Rent a small staging server (needed before the gates of PK-02; until then PK-00 and PK-01 use a Docker stack, decision 2).
- [ ] Open an email-sending account and an error-monitoring account.
- [ ] Choose the product name and domain before week 16.

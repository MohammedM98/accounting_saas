# Accounting SaaS — project rules

A cloud accounting program for Arabic-speaking small and medium businesses. Arabic, right to left. Laravel API in `backend/`, React + TypeScript + Vite in `frontend/`, plan files in `docs/`.

The owner reads Arabic. Talk to the owner in Arabic. Write code, commit messages and the reference files in `docs/` in English; Arabic summaries go in `docs/ar/`.

## Where things are

| Need | File |
| --- | --- |
| Scope, packages, workflow | `docs/accounting-saas.md` |
| The ordered list of steps and which one is next | `docs/steps.md` |
| How code and plan files are written (money, API, structure, abilities, glossary) | `docs/conventions.md` |
| The full instructions of each planning step | `docs/briefs/ST-nn.md` |
| The owner's answers to the open questions | `docs/decisions.md` |
| Tables and columns | `docs/database.md` |
| Fixed rules (R), validations (V), security baseline (SB), automatic entries | `docs/rules.md` |
| The 56 screens | `docs/screens/S1.md` … `S5.md` |
| The 13 packages and their coded steps | `docs/packages/PK-00.md` … `PK-12.md` |
| The visual reference the interface is modelled on | `docs/ui-references.md` |
| UI prompts | `docs/ui-prompts.md` |
| Tests and automation | `docs/tests.md` |
| What each session built, and where the last one stopped | `docs/progress.md` |

A file that does not exist yet has not been written yet; its step in `docs/steps.md` says so.

## One step per session

1. Read `docs/steps.md`. Do the one step you were given, and nothing from the next step.
2. If a step its "Needs" line names is not ticked, stop and say so.
3. Read `docs/conventions.md`, the step's brief or package file, and the plan files it names, before writing anything. Follow the brief's format exactly; `scripts/check-docs.py` counts headings.
4. Do not guess. If the plan files do not answer a question, take the safest reading, write it under "Points for the owner" in the step's Arabic summary, and say it in the report.
5. When the plan and the task disagree, the plan wins, or the plan is changed first in its own commit.

## Closing a step: test, then review, then report

No step is done until all three are done, in this order.

1. **Test.** Run `./scripts/check.sh`. It must end with `ALL CHECKS PASSED`. For code steps the test is written first and seen to fail. Start MySQL and Redis with `./scripts/dev-services.sh` when a test needs them.
2. **Review.** Run `/code-review` on the change, then `/ponytail-review`. Fix what they find and run the test again. A step that touches a screen also gets the `ui-ux-pro-max` pre-delivery checklist and an `unslop` audit (read its `references/rtl.md` first). A package's last step also gets `/security-review`.
3. **Report.** Tick the step where it is listed (`docs/steps.md` for planning steps, `docs/packages/PK-nn.md` and its Arabic summary for build steps), add the step's entry to `docs/progress.md` (format at the top of that file), commit with the step code first in the message, push, and tell the owner in Arabic: what was done, what the test printed, what the review found and what was fixed, and anything not checked.

## Progress log

`docs/progress.md` is the project's memory between sessions. Read its last entries before starting a step. Every session that finishes a step appends one entry before it opens its pull request: the step, the date, the branch, what was built, the test result, what the review fixed, open points and decisions, and the next step. A session that stops before finishing appends an entry saying where it stopped and what is left. Entries are only added, never rewritten.

Never tick a step whose test failed. Never skip or weaken a test to make it pass.

## Which skill for which job

| Job | Skill |
| --- | --- |
| Building one step of a package, start to pull request | `build-step` (`/build-step PK-nn-Pn-nn`) |
| Writing or changing code | `ponytail` (smallest complete change) |
| Reviewing a change | `code-review`, then `ponytail-review` |
| Auditing a whole package before its gates | `ponytail-audit`, `security-review` |
| Visual direction, colours, type, UX rules for a screen | `ui-ux-pro-max`, `frontend-design:frontend-design` |
| Polishing a built screen | `unslop` |
| Charts on the dashboard and reports | `dataviz` |
| Excel files (opening-balance template, the hand-calculated scenario) | `xlsx` |
| Walking through the running app (gate G5) | `run` |
| Hooks, subagents and automation for this repository | `claude-automation-recommender` |

## Rules of the code (refuse any change that breaks one)

- Every amount enters the books through `PostingService` only. Nothing else writes to `journal_entries` or `journal_lines`.
- Money is `decimal(18,4)` in MySQL and a string through PHP (`bcmath`) and JSON. Never a float.
- Every company-owned model carries `tenant_id` and the automatic company filter.
- A posted entry is never edited or deleted; it is reversed by a new entry.
- A locked period accepts nothing.
- Posting only to final accounts, never to a group account.
- A screen contains no calculation; the API returns every total.
- Nothing with history is deleted.

## Git

- Branch name: the step code and a short name, for example `ST-01-database` or `PK-05-P2-03-posting-service`.
- Commit message starts with the step code.
- Merge only through a pull request with green checks.

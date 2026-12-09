---
name: build-step
description: Build one step of docs/packages/PK-nn.md from start to pull request, in the order CLAUDE.md sets. Use only when a prompt names a build step code (PK-nn-Pn-nn) to build, for example "/build-step PK-05-P3-02".
argument-hint: <step code, e.g. PK-05-P3-02>
---

# Build one step: $ARGUMENTS

CLAUDE.md wins over this file wherever they differ; read it first. This file adds no rule and removes none: it puts CLAUDE.md's rules in the order a cloud build session meets them, with the notes on this environment that the setup script and the SessionStart hook do not cover.

The main branch is `claude/epic-goodall-vxb26a`. The repository is `MohammedM98/accounting_saas`.

## 0. Ready (before reading the plan)

- The SessionStart hook (`.claude/hooks/session-start.sh`) has already started MySQL and Redis, set `origin/HEAD` and printed `session-start: ready for ./scripts/check.sh` or what is missing. If its line is not in the context, run `./scripts/dev-services.sh` (must print `mysql: 8… redis: PONG`) and `git remote set-head origin claude/epic-goodall-vxb26a`.
- If something is missing, it was not installed by the environment's setup script: follow `docs/review/automation/recommendations.md` 4.1 by hand for that part only (Composer zips built from git at the `composer.lock` refs, never a changed lock; `backend/.env` from `.env.example` with `php artisan key:generate`, `CHROMIUM_PATH=/opt/pw-browsers/chromium` and `CHROMIUM_NO_SANDBOX=true`, or five PDF tests fail; `npm ci`; gitleaks 8.21.2 with CI's checksum). Say in the progress entry what was missing.
- A step that changes `composer.lock` builds the new packages' zips from git the same way before `composer install`.
- Branch `<step code>-<short name>` from `origin/claude/epic-goodall-vxb26a`, unless the prompt names another.

Things this environment cannot do, so do not try them: build the app's Docker image (the CI `stack` job builds and runs the stack); push a tag (the owner places tags); use `gh pr`, `gh issue` or GraphQL (only `gh api` REST works); run `npx playwright install` (Chromium is at `/opt/pw-browsers`).

## 1. Read, in this order

1. The step's block in `docs/packages/PK-nn.md`. If a step its "Needs" line names is not ticked, stop and report it (CLAUDE.md, "One step per session").
2. The last three entries of `docs/progress.md`.
3. `docs/conventions.md`, then every plan file the step's block names (screens, rules, database, tests), and `docs/decisions.md` where the block points at a decision.

Do the one step, and nothing from the next one. Where the plan does not answer a question, take the safest reading and write it under the step's points for the owner in `docs/ar/packages-PK-nn.md`.

## 2. Tests first, on their own commit

- Write the tests the step's block names, by their names. Run only them (`php artisan test --filter='…'` in `backend/`, `npx vitest run <files>` in `frontend/`) and see each fail for the right reason. Commit them as `<step code> tests first`.
- Never change, skip or loosen an existing assertion, and never raise a timeout, to make a test pass. When an existing test has to change because the plan changed, say why in the progress entry and show that the new assertion is at least as strict.

## 3. Build with the smallest complete change

Use `ponytail`. The inner loop is the step's own tests and the files around them; `./scripts/check.sh` is for the close (it takes about four minutes). The rules of the code in CLAUDE.md hold on every line (`PostingService` only, money as `decimal(18,4)` strings, `tenant_id` on every company model, no edit of a posted entry, no posting to a locked period or a group account, no calculation on a screen, no delete of anything with history).

## 4. Close: test, review, report (CLAUDE.md, in this order)

### Test

1. `./scripts/check.sh` must end with `ALL CHECKS PASSED`.
2. `scripts/test-guard.sh origin/claude/epic-goodall-vxb26a` lists what the branch did to the tests (removed assertions, new skips/todos/onlys, timeouts, deleted test files, check and CI config). Explain every line it prints in the progress entry: a `todo` the block names, a timeout and why, an assertion and the one that replaced it.

### Review

3. Run `/code-review` on the change, then `/ponytail-review`, each in a `general-purpose` subagent given the diff against `origin/claude/epic-goodall-vxb26a` (`origin/HEAD`). Fix what they find, then run `./scripts/check.sh` again.
4. A step that touches a screen also gets:
   - the `ui-ux-pro-max` pre-delivery checklist, and an `unslop` audit after reading its `references/rtl.md`;
   - screenshots against the real backend: write `frontend/e2e-review/<step code>.review.ts` (copy `example.review.ts`: keep its `beforeAll`, register, open the screen, wait for its data, then `shoot()` each state the screen part names), then run `scripts/review-shots.sh <step code>`. It takes 1280 and 390, light and dark, into `docs/review/<step code>/`, reduced to 64 colours. Open and look at every image before writing about it; fix what they show (sideways scroll, clipped text, wrong direction, contrast) and take them again. Commit the images and the `.review.ts` file.
5. A package's last step also gets `/security-review`.

### Report

6. A decision taken under the owner's delegation takes its number from `scripts/next-decision.sh`; `scripts/check-docs.py` refuses a repeated or skipped number.
7. Tick the step in `docs/packages/PK-nn.md` and in `docs/ar/packages-PK-nn.md`, after the test and the review passed (never a step whose test failed).
8. Append one entry to `docs/progress.md` in the format at its top. Never change an older entry.
9. Commit with the step code first in the message. Before opening the pull request, merge the main branch: `git fetch origin claude/epic-goodall-vxb26a && git merge --no-edit FETCH_HEAD`. A conflict in `docs/progress.md` keeps both entries, in merge order; any other conflict is resolved and `./scripts/check.sh` run again.
10. Push (`git push -u origin <branch>`), then open the pull request against `claude/epic-goodall-vxb26a` with `gh api -X POST repos/MohammedM98/accounting_saas/pulls -f title='<step code> …' -f head=<branch> -f base=claude/epic-goodall-vxb26a -f body=…`.
11. Wait for the `checks`, `stack` and `e2e` jobs to be green (subscribe to the pull request's activity, or read `gh api repos/MohammedM98/accounting_saas/commits/<sha>/check-runs`). A job that failed on a 429 or a download error may be re-run once. A real failure is fixed with a new commit and the test run again. Never push an empty commit, never close and reopen the pull request to start CI, never skip or weaken a test to get green. Do not merge: the managing session merges.
12. Report:
    - to the managing session, with `send_message` to session `@parent`, in English: the pull request number, the head SHA, the `check.sh` result line, the CI result, what the reviews found and fixed, `test-guard`'s lines and their explanations, and anything not done or not checked;
    - to the owner, in Arabic, in the final message: what was done, what the test printed, what the review found and fixed, and what was not checked.

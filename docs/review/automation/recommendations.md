# Claude Code automations for the build sessions

Report only. Nothing below is applied: every file named here is a proposal for a later commit, which the managing session or the owner may take, change or refuse. Written on 09/12/2026 from `claude/epic-goodall-vxb26a` at `db880e8` (PK-04-P4-03 merged), with the `claude-automation-recommender` skill.

## Contents

1. What was read and what was run
2. The project as the recommender sees it
3. Ranking
4. The recommendations
5. Considered and not recommended
6. How to take them

---

## 1. What was read and what was run

Read: `CLAUDE.md`, `docs/accounting-saas.md` (B4 and B5: one step a session, 8 steps a working day), `docs/conventions.md`, `docs/tests.md` (sections 8, 9, 10, 11), `.claude/settings.json`, `.claude/skills/`, `scripts/` (`check.sh`, `dev-services.sh`, `stack.sh`), `.github/workflows/` (`ci.yml`, `nightly.yml`, `deploy-staging.yml`), the last ten entries of `docs/progress.md`, `docs/decisions.md` (the numbering), `frontend/e2e/design-review.spec.ts` and `docs/design-review/README.md`, and the cloud environment's current setup script (read with the environment tool; it installs `mysql-server` and `php8.3-bcmath` only).

Remaining work, counted from the unticked step lines of `docs/packages/PK-04.md` … `PK-12.md`: 212 lines (the managing session counts 227 steps; the difference is steps not written as `- [ ]` lines), of which 49 are screen steps (`-P4-`).

Run in this session, in a fresh container, and seen to work (times are wall-clock here):

| Command | Result |
| --- | --- |
| `composer install --prefer-dist` (what CI runs) | Failed after **7 min 26 s**: every GitHub zip refused ("Could not authenticate against github.com"), each package fell back to git one by one, and `phpstan/phpstan` has no `source` in `composer.lock`, so it cannot fall back and the install stops |
| `composer install --prefer-source` alone | Failed in 1.5 s on the same phpstan zip (403 on `api.github.com/repos/phpstan/phpstan/zipball/…`) |
| phpstan's zip built from git (`git fetch --depth 1` of the lock's commit, `git archive --format=zip`) into `~/.cache/composer/files/phpstan/phpstan/<sha1 of the dist URL>.zip`, then `composer install --prefer-source` | Worked, 1 min 03 s (git caches warm from the first try); `composer.lock` unchanged |
| The same with an empty Composer cache (what every new container has), in a scratch copy of `composer.json` and `composer.lock` | Worked, **7 min 50 s**: `--prefer-source` clones every package's whole history |
| **Every** locked GitHub zip built the same way (depth 1, 8 at a time, 138 zips) into an empty cache, then `composer install --prefer-dist` | Worked, **17 s + 3 s**. Every file of the resulting `vendor/` is byte-identical to the `--prefer-source` one (`diff -rq`, `.git` excluded); the source tree only has extra files the packages mark `export-ignore`, which GitHub's zips and CI's install leave out too |
| The real `backend/vendor` replaced by that install, then `./scripts/check.sh` | ALL CHECKS PASSED (4 min 14 s) |
| `cp .env.example .env && php artisan key:generate` | Worked |
| `npm ci` in `frontend/` | Worked, 12 s |
| `./scripts/dev-services.sh` | Worked: `mysql: 8.0.46 … redis: PONG` |
| gitleaks 8.21.2 downloaded from its GitHub release, `sha256sum -c` with CI's checksum `5bc41815…16e3ba` | Worked: `OK`, `gitleaks version` → `8.21.2` (the release download is not refused, only the Composer zips are) |
| `git symbolic-ref refs/remotes/origin/HEAD` | Failed: "not a symbolic ref" (the review skills' default base) |
| `./scripts/check.sh` with `.env` copied from `.env.example` as the task said | **Failed**: 5 tests of `AccountsExportTest` answer 500, "Chromium could not print the PDF (exit 127): /usr/bin/chromium: not found". `.env.example` points at `/usr/bin/chromium`; the cloud image has Chromium at `/opt/pw-browsers/chromium`. The progress log shows each session since PK-04-P3-04 setting `CHROMIUM_PATH` by hand |
| `./scripts/check.sh` after the proposed setup script wrote `.env` (with `CHROMIUM_PATH=/opt/pw-browsers/chromium`, `CHROMIUM_NO_SANDBOX=true`) | ALL CHECKS PASSED in 4 min 08 s: Pest 582 (577 passed, 5 skipped, 14,349 assertions), Vitest 450 passed and 2 todo, Pint, Larastan, `composer audit` clean, `npm audit` one low advisory (under the `high` gate), gitleaks no leak |
| The proposed setup script of 4.1, run whole from `/home/user` after removing `backend/vendor`, `backend/.env`, `frontend/node_modules`, `/usr/local/bin/gitleaks`, the Composer cache and `origin/HEAD` | Exit 0 in **35 s**; printed only `g.tgz: OK` and npm's count; then `gitleaks version` 8.21.2, `origin/HEAD` → `claude/epic-goodall-vxb26a`, `composer.lock` unchanged, and `./scripts/check.sh` ALL CHECKS PASSED (4 min 12 s, the same counts) |
| The proposed `scripts/test-guard.sh` of 4.4, against the six last merged steps | Worked; it listed each step's new `todo`s and timeouts, the nightly workflow change of PK-04-P3-08, and one removed assertion in PK-04-P4-02 (`expect(... 'شجرة الحسابات' ...)` in `accounts/tree/Page.test.tsx`), which is exactly the kind of line the managing session has to read |

Not run: the hooks of 4.3, 4.6 and 4.7 (they need `.claude/settings.json`, which this task may not change), the screenshot harness of 4.5 (it needs files in `frontend/`), the skill of 4.2, the subagents and the MCP server. Each says so again where it is described.

## 2. The project as the recommender sees it

- **Type**: Laravel 12 API on PHP 8.3 (`backend/`), React + TypeScript + Vite (`frontend/`), MySQL 8 and Redis, Arabic right to left.
- **Tests**: Pest (Unit, Feature, Arch), Vitest, Playwright (desktop and phone), Pint, Larastan, `composer audit`, `npm audit`, gitleaks; one command, `./scripts/check.sh`, the same in CI.
- **Already in place**: the skills `ponytail`, `ponytail-review`, `ponytail-audit`, `ui-ux-pro-max`, `unslop`, `claude-automation-recommender` in `.claude/skills/`; `.claude/settings.json` only sets the compaction window; no hooks, no subagents, no `.mcp.json`.
- **The workflow** that shapes every recommendation: one cloud child session per step, started by a managing session, in a fresh container each time. So any minute of setup is paid 227 more times, and anything a child has to remember from a pasted paragraph is a chance to forget it.

## 3. Ranking

Minutes saved per step are estimates from this session's timings and from the friction the last ten progress entries record. "All steps" averages over the 212 counted steps; screen-only items are averaged too.

| # | Recommendation | Kind | File | Min saved per step (all steps) | Risk to the checks | Secret risk |
| --- | --- | --- | --- | --- | --- | --- |
| 4.1 | Cloud setup script: Composer zips built from git (20 s instead of a 7.5 min failure or an 8 min source install), `.env` with Chromium's path, npm, gitleaks with checksum, `origin/HEAD` | Setup script | the environment's setup script | **15–25** | None: installs what check.sh needs, changes no check; warns if `composer.lock` changed | None: no key is written; `APP_KEY` is generated locally into the git-ignored `.env` |
| 4.2 | `build-step` skill: the pasted setup paragraph and the close-out order as one file | Skill | `.claude/skills/build-step/SKILL.md` | **5–8** (child and managing session together) | Low: restates CLAUDE.md, which still wins | None |
| 4.3 | SessionStart hook: services, `origin/HEAD`, a readiness line | Hook | `.claude/hooks/session-start.sh`, `.claude/settings.json` | **3–5** | None | None |
| 4.4 | `test-guard`: script plus a read-only subagent that reads what a branch did to the tests | Script, subagent | `scripts/test-guard.sh`, `.claude/agents/test-guard.md` | **4–6** (managing session) | Raises the bar: a new report, no check weakened | None |
| 4.5 | Screenshot harness for screen steps | Script, Playwright config | `scripts/review-shots.sh`, `frontend/e2e-review/` | 15–20 per screen step, **3.5–4.5** averaged | None: not a gate, refuses a database not ending in `_e2e` | None: demo passwords come from the environment as today |
| 4.6 | PostToolUse format hook: Pint and ESLint `--fix` on the edited file | Hook | `.claude/hooks/format.sh`, `.claude/settings.json` | **2–4** | None: check.sh still runs `pint --test` and `eslint --max-warnings 0` | None |
| 4.7 | PreToolUse guard hook: no force push, no merge, no `--no-verify`, no rewrite of a progress entry, no edit of a lock file by hand | Hook | `.claude/hooks/guard.sh`, `.claude/settings.json` | 0–1 (safety) | Raises the bar | Blocks `cat`/`git add` of `.env` files |
| 4.8 | Parallel reviews: `/code-review` and `/ponytail-review` started together in two subagents | Workflow (CLAUDE.md wording) | `CLAUDE.md` line "Run /code-review … then /ponytail-review" | 4–8 | Low; needs the owner, because CLAUDE.md says "then" | None |
| 4.9 | Decision numbers: `scripts/next-decision.sh` and a uniqueness check in `check-docs.py` | Script, check | `scripts/next-decision.sh`, `scripts/check-docs.py` | 1–2, and no renumbering after a parallel merge | Raises the bar | None |
| 4.10 | context7 MCP server for Laravel 12, Pest 3, React 19, Vite docs | MCP | `.mcp.json` | 0–2 | None | Low: sends library names and questions, never code; needs a network host allowed |

## 4. The recommendations

### 4.1 Cloud setup script (15–25 minutes a step)

**What it automates.** Every child today spends its first quarter hour or more on: a `composer install` that fails after 7.5 minutes, building phpstan's zip by hand and then an 8-minute `--prefer-source` install, `.env` and its key, `CHROMIUM_PATH` for the PDF tests (without it 5 tests fail), `npm ci`, downloading gitleaks and checking its sum, and `git remote set-head` once a review skill has failed.

The key finding: GitHub refuses only its zip API (`api.github.com/repos/…/zipball/…`), not git. So the script builds each locked zip itself from git at the lock's exact commit, with a depth-1 fetch, eight at a time, into Composer's cache under the name Composer looks for (the sha1 of the dist URL). `composer install --prefer-dist` then installs from the cache in 3 s, the same way CI does. If anything in that fails, it falls back to `--prefer-source`. The environment `accounting_saas` already has a setup script (MySQL and bcmath); this replaces it with one that also does the rest, before Claude starts.

**File.** The setup script of the cloud environment `accounting_saas` (personal), changed with the environment tool (`update_environment`, "replaces the existing setup script") or in Settings. Not a repository file. The owner approves the change in the prompt that tool shows.

**Content.** Standalone, 56 lines, none over 200 bytes, idempotent, never stops a session from starting (every part may fail; check.sh then says what is missing). It reads the packages and commits from `composer.lock`, so a lock change needs no edit here.

```bash
#!/bin/bash
# accounting_saas cloud setup: MySQL, PHP bcmath, Composer (no GitHub zip API), .env, npm, gitleaks.
# Never blocks a session: every part may fail and the session still starts; check.sh says what is missing.
export DEBIAN_FRONTEND=noninteractive COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1
APT_OPTS="-o Acquire::Retries=1 -o Acquire::http::Timeout=20 -o Acquire::https::Timeout=20"
for attempt in 1 2; do
  timeout 180 apt-get $APT_OPTS update -qq && timeout 180 apt-get $APT_OPTS install -y -qq mysql-server php8.3-bcmath && break
  sleep 5
done

# gitleaks, the version and checksum of CI (.github/workflows/ci.yml).
if [ "$(gitleaks version 2>/dev/null)" != "8.21.2" ]; then
  t=$(mktemp -d)
  curl -sSfL -o "$t/g.tgz" https://github.com/gitleaks/gitleaks/releases/download/v8.21.2/gitleaks_8.21.2_linux_x64.tar.gz \
    && echo "5bc41815076e6ed6ef8fbecc9d9b75bcae31f39029ceb55da08086315316e3ba  $t/g.tgz" | sha256sum -c - \
    && tar -xzf "$t/g.tgz" -C /usr/local/bin gitleaks
  rm -rf "$t"
fi

R=accounting_saas
[ -d "$R" ] || exit 0
git -C "$R" remote set-head origin claude/epic-goodall-vxb26a || true   # review skills read origin/HEAD

if [ -f "$R/backend/composer.lock" ]; then
  # GitHub's zip API is refused here, git is not. Build each locked GitHub zip from git at the lock's
  # commit (depth 1, 8 at a time) into Composer's cache under the sha1 of its dist URL; then install.
  cache=$HOME/.cache/composer/files
  php -r '$l=json_decode(file_get_contents($argv[1]),true);
    foreach(array_merge($l["packages"],$l["packages-dev"]) as $p){$d=$p["dist"]??null;
      if(!$d||$d["type"]!=="zip"||!str_contains($d["url"],"api.github.com"))continue;
      $s=$p["source"]["url"]??preg_replace("#https://api.github.com/repos/(.+)/zipball/.*#","https://github.com/$1.git",$d["url"]);
      echo $p["name"]," ",$s," ",$d["reference"]," ",$d["url"],"\n";}' "$R/backend/composer.lock" |
  while read -r name src ref url; do
    zip="$cache/$name/$(printf %s "$url" | sha1sum | cut -d' ' -f1).zip"
    [ -s "$zip" ] || echo "$name $src $ref $zip"
  done |
  xargs -P 8 -L 1 bash -c 't=$(mktemp -d); mkdir -p "$(dirname "$4")"
    git -C "$t" init -q && git -C "$t" fetch -q --depth 1 "$2" "$3" \
      && git -C "$t" archive --format=zip --prefix="${1//\//-}/" -o "$4.tmp" FETCH_HEAD && mv "$4.tmp" "$4"
    rm -rf "$t" "$4.tmp"' _
  (cd "$R/backend" && timeout 900 composer install --prefer-dist --no-progress -q) \
    || (cd "$R/backend" && timeout 1200 composer install --prefer-source --no-progress -q) || echo "setup: composer install failed"
  git -C "$R" diff --quiet -- backend/composer.lock || echo "setup: WARNING composer.lock changed"
  if [ ! -f "$R/backend/.env" ]; then
    cp "$R/backend/.env.example" "$R/backend/.env"
    # The preinstalled Chromium prints the PDF exports; the container runs as root (decision 84).
    sed -i -e 's|^CHROMIUM_PATH=.*|CHROMIUM_PATH=/opt/pw-browsers/chromium|' \
      -e 's|^CHROMIUM_NO_SANDBOX=.*|CHROMIUM_NO_SANDBOX=true|' "$R/backend/.env"
    (cd "$R/backend" && php artisan key:generate -n -q) || true
  fi
fi

if [ -f "$R/frontend/package-lock.json" ]; then
  (cd "$R/frontend" && timeout 600 npm ci --no-audit --no-fund --loglevel=error) || echo "setup: npm ci failed"
fi
exit 0
```

**What was run.** The whole script, from `/home/user`, on a container stripped back to cold (section 1): exit 0 in 35 s, then `./scripts/check.sh` ALL CHECKS PASSED. One thing a running session cannot prove: that the setup phase, which runs before Claude starts, goes through the same network proxy as the session. If it does not, the git fetches and the gitleaks download fail quietly (the script never blocks), and the child falls back to today's manual steps; the first child after the change should say in its progress entry whether `vendor/` and `gitleaks` were there when it started.

**Not in it, on purpose.** `./scripts/dev-services.sh` (a setup script should start no daemons; services started there may not survive into the session): that is the SessionStart hook of 4.3. `npx playwright install`: the browser is preinstalled at `/opt/pw-browsers`, and the platform says not to install another.

**Risk.** It changes no check: `check.sh`, CI and `composer.lock` are untouched; the lock warning makes a drift visible. Each zip is built from the lock's own commit (`dist.reference`, the same as `source.reference`), and the installed files were compared byte for byte with a source install; Composer does not verify a dist checksum here because the lock has an empty `shasum` for GitHub zips, the same as in CI. A zip that a fetch left half-written is never used: it is written to `.tmp` and renamed only when `git archive` succeeded. No secret: `APP_KEY` is made locally by `key:generate` into the git-ignored `.env` (gitleaks allowlists `backend/.env`); the database password `app` is the local-only one `dev-services.sh` and `phpunit.xml` already hold. The `.env` lines for Chromium are the same values the last five entries set by hand in the shell.

**Saves.** 7.5 min of failing install, 3–6 min of building the zip by hand, about 1–8 min of `--prefer-source` (depending on how warm git is), 1–2 min of gitleaks and `.env`, the Chromium failures and their diagnosis, and the review skill's failed first call: 15–25 min a step, about 55–90 hours over the remaining steps. The 35 s it costs is spent before Claude starts.

**Also worth committing** (optional, same content): the zip builder as `scripts/composer-zips.sh`, so a step that changes `composer.lock` (as PK-04-P3-04 did for openspout) can run it again in the session; the setup script then calls it when it exists.

### 4.2 `build-step` skill: one file instead of the pasted paragraph (5–8 minutes a step)

**What it automates.** The managing session pastes the same long setup and close-out paragraph into each child prompt, and each child reads and re-interprets it. A project skill holds it once; the child prompt shrinks to "Run `/build-step PK-05-P3-02`". It also carries the order the last entries show works (tests first on their own commit, the step's own tests in the inner loop, `check.sh` at close), which saves the full-suite reruns.

**File.** `.claude/skills/build-step/SKILL.md` (new).

**Content.**

```markdown
---
name: build-step
description: Run one build step of docs/packages/PK-nn.md from start to pull request, in the order CLAUDE.md sets. Use when a prompt names a step code (PK-nn-Pn-nn) to build.
argument-hint: <step code, e.g. PK-05-P3-02>
disable-model-invocation: true
---

# Build one step: $ARGUMENTS

CLAUDE.md wins over this file wherever they differ. This file only puts its rules in order.

## 0. Ready (2 minutes, before reading the plan)
- `git status`, `git log -1`, `git symbolic-ref refs/remotes/origin/HEAD` (if it fails: `git remote set-head origin claude/epic-goodall-vxb26a`).
- `test -d backend/vendor && test -f backend/.env && test -d frontend/node_modules && gitleaks version` must print `8.21.2`. If any is missing, follow docs/review/automation/recommendations.md 4.1 by hand and say so in the progress entry.
- `./scripts/dev-services.sh` must print `mysql: 8… redis: PONG`.
- Branch: `<step code>-<short name>` from `origin/claude/epic-goodall-vxb26a`.

## 1. Read (in this order)
`docs/steps.md` is for planning steps; for this step read its block in `docs/packages/PK-nn.md`, the previous step's tick, the last three entries of `docs/progress.md`, `docs/conventions.md`, and every plan file the block names. If the previous step is not ticked: stop and report.

## 2. Tests first, on their own commit
- Write the step's named tests exactly as the package names them. Run only them (`php artisan test --filter='<names>'`, `npx vitest run <files>`) and see them fail for the right reason. Commit `<step code> tests first`.
- Never change an existing assertion to make it pass. If an existing test must change, write why in the progress entry ("not weakened: …").

## 3. Build with the smallest complete change (`ponytail`)
Inner loop: the step's own tests and the files around them, not the whole suite.

## 4. Close: test, review, report (CLAUDE.md order)
1. `./scripts/check.sh` → must end `ALL CHECKS PASSED`.
2. `scripts/test-guard.sh` (when it exists) and explain each line it prints in the progress entry.
3. `/code-review` then `/ponytail-review` (subagents). Fix, then `./scripts/check.sh` again.
4. Screen steps also: `ui-ux-pro-max` pre-delivery checklist, `unslop` (read `references/rtl.md` first), screenshots at 1280 and 390, light and dark, into `docs/review/<step code>/` (`scripts/review-shots.sh` when it exists). A package's last step also: `/security-review`.
5. Decision taken under delegation: number from `scripts/next-decision.sh` (when it exists), else the last row of `docs/decisions.md` + 1.
6. Tick the step in `docs/packages/PK-nn.md` and its Arabic summary, append one entry to `docs/progress.md` (format at its top; never edit an older entry), commit `<step code> …`, push, open the pull request against `claude/epic-goodall-vxb26a` with `gh api -X POST repos/MohammedM98/accounting_saas/pulls`.
7. Report to the managing session (`@parent`): PR number, head SHA, check.sh result line, what the reviews fixed, anything not checked.
```

**Risk.** It adds no rule and removes none; it tells the child to stop where CLAUDE.md does. A drift between the skill and CLAUDE.md is the one risk, so the skill says CLAUDE.md wins and names no rule of its own. Not run: it is a new file under `.claude/`, which this task may not add.

**Saves.** Writing and reading the paragraph (2–3 min on each side), and the reruns of `check.sh` a child does when it runs the full suite as its inner loop (one full `check.sh` here takes about 4 min 10 s): 5–8 min a step.

### 4.3 SessionStart hook: services and a readiness line (3–5 minutes a step)

**What it automates.** `./scripts/dev-services.sh` (MySQL and Redis, which a setup script cannot leave running), `origin/HEAD`, and one line that tells the child what is missing before it finds out from a failed test.

**Files.** `.claude/hooks/session-start.sh` (new) and `.claude/settings.json` (a `hooks` key next to the existing `env`).

```bash
#!/usr/bin/env bash
# SessionStart: start the local services and say what is ready. Cloud sessions only; never fails.
[ "${CLAUDE_CODE_REMOTE:-}" = "true" ] || exit 0
cd "${CLAUDE_PROJECT_DIR:-.}" || exit 0
git symbolic-ref -q refs/remotes/origin/HEAD >/dev/null || git remote set-head origin claude/epic-goodall-vxb26a >/dev/null 2>&1
services=$(timeout 60 ./scripts/dev-services.sh 2>&1 | tail -1)
missing=()
[ -d backend/vendor ] || missing+=("backend/vendor (composer install, recommendations 4.1)")
[ -f backend/.env ] || missing+=("backend/.env")
[ -d frontend/node_modules ] || missing+=("frontend/node_modules (npm ci)")
[ "$(gitleaks version 2>/dev/null)" = "8.21.2" ] || missing+=("gitleaks 8.21.2")
echo "session-start: $services"
if [ ${#missing[@]} -eq 0 ]; then echo "session-start: ready for ./scripts/check.sh"; else printf 'session-start: missing %s\n' "${missing[@]}"; fi
exit 0
```

```json
{
  "env": { "CLAUDE_CODE_AUTO_COMPACT_WINDOW": "400k" },
  "hooks": {
    "SessionStart": [
      { "hooks": [ { "type": "command", "command": "\"$CLAUDE_PROJECT_DIR\"/.claude/hooks/session-start.sh", "timeout": 90 } ] }
    ]
  }
}
```

**Risk.** None to the checks; it starts the services every step already starts. It runs only where `CLAUDE_CODE_REMOTE=true` (seen set in this session), so the owner's own machine is untouched. Its output goes into the child's context, so it prints no value from `.env`.

**Saves.** 3–5 min a step (the failed first review call and its `set-head`, the services, the hunt for what is missing).

### 4.4 `test-guard`: what a branch did to the tests (4–6 minutes a step, managing session)

**What it automates.** The managing session checks by hand that no test was weakened before it merges. A deterministic list makes that a read of a few lines: assertions removed (a line moved unchanged is not counted), `skip`/`todo`/`only` added, timeouts added or removed, test files deleted, and any change to `check.sh`, the workflows or the lint and test configs. A read-only subagent then explains each line against the progress entry.

**Files.** `scripts/test-guard.sh` (new) and `.claude/agents/test-guard.md` (new).

```bash
#!/usr/bin/env bash
# Lists what a branch did to the tests, for the "no test was weakened" check.
# Usage: scripts/test-guard.sh [base]   (default: origin/HEAD)
# Prints removed assertions, new skips/todos/onlys, deleted test files and changed timeouts.
# Exit 1 when any is found, so a reviewer must read and explain each one; 0 when there is none.
set -euo pipefail
cd "$(dirname "$0")/.."
base=${1:-origin/HEAD}
mb=$(git merge-base "$base" HEAD)
paths=(backend/tests frontend/src frontend/e2e)
tests='(Test\.php|\.test\.tsx?|\.spec\.ts)$'
found=0
show() { [ -n "$2" ] && { echo "== $1"; echo "$2"; found=1; } || true; }

diff=$(git diff -U0 "$mb" -- "${paths[@]}" | awk -v re="$tests" '/^\+\+\+ /{f=substr($2,3); keep=(f ~ re)} keep && /^[-+][^-+]/{print f": "$0}')
# A line removed and added again unchanged (moved, re-indented) is not a removal.
added=$(sed -nE 's/^[^:]+: \+[[:space:]]*//p' <<<"$diff" | sort -u)
removed=$(grep -E '^[^:]+: -' <<<"$diff" | while IFS= read -r l; do t=$(sed -E 's/^[^:]+: -[[:space:]]*//' <<<"$l"); grep -qxF -- "$t" <<<"$added" || echo "$l"; done)
show "assertions removed" "$(grep -E '^[^:]+: -.*(expect\(|->assert|assert[A-Z]|toBe|toEqual|toHave|toMatch|toThrow|toContain)' <<<"$removed" || true)"
show "skips, todos and onlys added" "$(grep -E '^[^:]+: \+.*(->skip\(|->todo\(|\btodo\(|\.skip\(|\.only\(|markTestSkipped|test\.fixme)' <<<"$diff" || true)"
show "timeouts removed or added" "$(grep -iE '^[^:]+: -.*timeout' <<<"$removed"; grep -iE '^[^:]+: \+.*timeout' <<<"$diff" || true)"
show "test files deleted" "$(git diff --name-only --diff-filter=D "$mb" -- "${paths[@]}" | grep -E "$tests" || true)"
show "check, CI and lint config changed" "$(git diff --name-only "$mb" -- scripts/check.sh .github/workflows backend/phpstan.neon backend/pint.json backend/phpunit.xml frontend/eslint.config.js frontend/playwright.config.ts frontend/vite.config.ts .gitleaks.toml || true)"
[ "$found" = 0 ] && echo "test-guard: no removed assertion, skip, timeout change or deleted test file"
exit "$found"
```

```markdown
---
name: test-guard
description: Read-only check, before a merge, that a branch weakened no test. Use on a build step's branch after check.sh passed.
tools: Bash, Read, Grep, Glob
---
Run `scripts/test-guard.sh origin/claude/epic-goodall-vxb26a`. For each line it prints, read the test around it and the step's entry in docs/progress.md, and answer one of: "new" (a test or todo the step's package block names), "explained" (the entry says why, and the assertion is replaced by one at least as strict: quote both), or "WEAKENED" (anything else). Also compare the Pest and Vitest totals in the entry with the previous entry: a fall in passed tests needs an explanation. Change no file. End with one line: `test-guard: N lines, all new or explained` or `test-guard: WEAKENED: <file:line> …`.
```

**What was run.** The script, from a scratch copy placed in each tree, against the six last merged steps (PK-04-P3-06 … PK-04-P4-03). It printed the `todo('PK-05')` lines each step added on purpose, the new `{ timeout: 3000 / 6000 / 10000 }` waits, the race tests' `->timeout(60)`, `nightly.yml` for PK-04-P3-08, and one removed assertion in PK-04-P4-02 (`accounts/tree/Page.test.tsx`: `expect(await screen.findByRole('heading', { name: 'شجرة الحسابات' }))…`), which a reviewer should match to its replacement. The subagent was not run.

**Risk.** Raises the bar only; it reads, never writes. A false "nothing found" is possible (an assertion weakened in place, `toBe(3)` → `toBeGreaterThan(0)`, shows as a removed and an added line, so it is listed; a changed fixture is not); it adds to the managing session's read, it does not replace it.

**Saves.** 4–6 min of the managing session's diff reading a step, and catches the timeout increases that the progress log shows were the usual quiet fix for slow runners.

### 4.5 Screenshot harness for the 49 screen steps (15–20 minutes a screen step)

**What it automates.** Each screen step sets up the same thing from scratch: a fresh `accounting_e2e` database, `php artisan serve` with `FRONTEND_URL`, the preview build, a registered company, 1280 and 390, light and dark, a file name scheme, the sideways-scroll check, the sticky-bar fix, and the 64-colour reduction. `design-review.spec.ts` already has the shooting part (`SCREENSHOT_ROUTES`), but at 1440, light only, into `frontend/test-results/`. The harness keeps the plumbing in one place; each step writes only the clicks that reach its states.

**Files.** `scripts/review-shots.sh` (new), `frontend/e2e-review/playwright.config.ts` (new), `frontend/e2e-review/shoot.ts` (new), and per step `frontend/e2e-review/<step code>.review.ts` (written by the step). A separate test folder, so CI's `npx playwright test` (test folder `e2e/`) never runs them.

```bash
#!/usr/bin/env bash
# Screenshots of one screen step for review: scripts/review-shots.sh PK-05-P4-02
# Fresh accounting_e2e database with the demo company, the backend on :8000, the preview on :4173,
# 1280 and 390, light and dark, into docs/review/<step>/ reduced to 64 colours. Not a gate.
set -euo pipefail
cd "$(dirname "$0")/.."
step=${1:?usage: $0 <step code>}
[ -f "frontend/e2e-review/$step.review.ts" ] || { echo "write frontend/e2e-review/$step.review.ts first" >&2; exit 2; }
export DB_DATABASE=accounting_e2e FRONTEND_URL=http://127.0.0.1:4173
case "$DB_DATABASE" in *_e2e) ;; *) echo "refusing a database not ending in _e2e" >&2; exit 2;; esac
mysql -uroot -e "CREATE DATABASE IF NOT EXISTS accounting_e2e CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; GRANT ALL ON accounting_e2e.* TO 'app'@'localhost';"
(cd backend && php artisan migrate:fresh --seed --force -q)
(cd backend && php artisan serve --port=8000 > /tmp/review-backend.log 2>&1) & server=$!
trap 'kill $server 2>/dev/null' EXIT
curl -sSf --retry 30 --retry-connrefused --retry-delay 1 -o /dev/null http://127.0.0.1:8000/up
(cd frontend && REVIEW_STEP="$step" npx playwright test --config e2e-review/playwright.config.ts --trace off)
python3 - "$step" <<'PY'
import sys; from pathlib import Path; from PIL import Image
src, dst = Path('frontend/test-results/review') / sys.argv[1], Path('docs/review') / sys.argv[1]
for p in sorted(src.glob('*.png')):
    dst.mkdir(parents=True, exist_ok=True)
    Image.open(p).convert('RGB').quantize(colors=64, method=Image.Quantize.MEDIANCUT, dither=Image.Dither.NONE).save(dst / p.name, optimize=True)
print(f"{len(list(dst.glob('*.png')))} files in {dst}")
PY
```

```ts
// frontend/e2e-review/playwright.config.ts: the review screenshots, never run by CI.
import { defineConfig, devices } from '@playwright/test';
import base from '../playwright.config';

const step = process.env.REVIEW_STEP ?? '';
const desktop = { ...devices['Desktop Chrome'], viewport: { width: 1280, height: 800 } };
const phone = { ...devices['Desktop Chrome'], viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true };
export default defineConfig({
  ...base,
  testDir: '.',
  testMatch: `${step}.review.ts`,
  workers: 1,
  projects: [
    { name: '1280', use: { ...base.use, ...desktop, colorScheme: 'light' } },
    { name: '1280-dark', use: { ...base.use, ...desktop, colorScheme: 'dark' } },
    { name: '390', use: { ...base.use, ...phone, colorScheme: 'light' } },
    { name: '390-dark', use: { ...base.use, ...phone, colorScheme: 'dark' } },
  ],
});
```

```ts
// frontend/e2e-review/shoot.ts: one screenshot named <name>-<project>.png, after the checks every screen owes.
import { expect, type Page, type TestInfo } from '@playwright/test';
import { expectArabicPage, expectNoHorizontalScroll } from '../e2e/support/page';

export async function shoot(page: Page, info: TestInfo, name: string) {
  await expectArabicPage(page);
  await expectNoHorizontalScroll(page);
  await page.evaluate(() => {
    for (const el of document.querySelectorAll<HTMLElement>('*')) if (getComputedStyle(el).position === 'sticky') el.style.position = 'static';
  });
  const file = `test-results/review/${process.env.REVIEW_STEP}/${name}-${info.project.name}.png`;
  await page.screenshot({ path: file, fullPage: true, animations: 'disabled' });
  expect(file).toBeTruthy();
}
```

A step's own file, for example `frontend/e2e-review/PK-04-P4-04.review.ts`, is then only its states:

```ts
import { test } from '@playwright/test';
import { register, emailOf } from '../e2e/support/page';
import { shoot } from './shoot';

test('PK-04-P4-04 review', async ({ page }, info) => {
  await register(page, emailOf('review', info.project.name));
  await page.goto('/fiscal-years');
  await shoot(page, info, 'list');
  // … open the dialog, fill it, shoot each state the step's screen part names
});
```

**Not run.** These files go under `frontend/` and `scripts/`, which this task may not change. The pieces they reuse exist and are used by CI today (`expectArabicPage`, `expectNoHorizontalScroll`, `register`, `emailOf` in `frontend/e2e/support/page.ts`; the preview `webServer` of `frontend/playwright.config.ts`; the reduction of `docs/design-review/README.md`). Check before taking: that `playwright.config.ts`'s `webServer` path resolves from `e2e-review/`, that `tsconfig`/ESLint include the new folder (or ignore it), and whether `colorScheme: 'dark'` is how the app switches theme (if the theme is a class or a stored setting, set it in `shoot.ts` instead).

**Risk.** Not a gate and not run by CI. It refuses a database whose name does not end in `_e2e`, as `frontend/e2e/support/backend.ts` does, so the dev database is never emptied. The demo users' passwords stay in the environment (tests.md section 10); `register` uses the spec's own test password, which is already in the repository.

**Saves.** 15–20 min of plumbing on each of the 49 screen steps (about 3.5–4.5 min averaged over every step), and the same names and sizes in every `docs/review/<step>/`, which makes the gate G5 and G7 comparisons easier.

### 4.6 PostToolUse format hook (2–4 minutes a step)

**What it automates.** `pint --test` and `eslint --max-warnings 0` failing inside `check.sh` after a long Pest run, then a fix and a second full run. The hook formats the one file just edited.

**Files.** `.claude/hooks/format.sh` (new), and a `PostToolUse` entry in `.claude/settings.json`.

```bash
#!/usr/bin/env bash
# PostToolUse on Edit|Write|MultiEdit: format the edited file. Never fails the edit.
f=$(jq -r '.tool_input.file_path // empty')
root=${CLAUDE_PROJECT_DIR:-.}
case "$f" in
  "$root"/backend/*.php) [ -x "$root/backend/vendor/bin/pint" ] && (cd "$root/backend" && vendor/bin/pint -q "$f") ;;
  "$root"/frontend/src/*.ts|"$root"/frontend/src/*.tsx|"$root"/frontend/e2e/*.ts)
    [ -d "$root/frontend/node_modules" ] && (cd "$root/frontend" && npx --no-install eslint --fix --quiet "$f") ;;
esac
exit 0
```

```json
"PostToolUse": [
  { "matcher": "Edit|Write|MultiEdit", "hooks": [ { "type": "command", "command": "\"$CLAUDE_PROJECT_DIR\"/.claude/hooks/format.sh", "timeout": 60 } ] }
]
```

**Risk.** None to the checks: `check.sh` still runs `pint --test` and ESLint with zero warnings, so nothing the hook misses gets through. It only rewrites formatting the linters would demand anyway. It never touches `docs/`, so the plan files' headings that `check-docs.py` counts are safe. Not run (needs `.claude/settings.json`).

**Saves.** One full `check.sh` rerun in about one step out of three, and the edit-format-edit turns: 2–4 min a step.

### 4.7 PreToolUse guard hook (safety, 0–1 minute a step)

**What it automates.** The rules a child must never break, enforced instead of remembered: no force push, no push to `claude/epic-goodall-vxb26a`, no merge, no `--no-verify`, no `git add` of a `.env`, no hand edit of `composer.lock`/`package-lock.json` (they change only through Composer and npm), and no change to an older entry of `docs/progress.md` (CLAUDE.md: entries are only added).

**Files.** `.claude/hooks/guard.sh` (new), and a `PreToolUse` entry in `.claude/settings.json`.

```bash
#!/usr/bin/env bash
# PreToolUse on Bash|Edit|Write|MultiEdit: refuse what CLAUDE.md forbids. Exit 2 blocks with the reason.
input=$(cat)
tool=$(jq -r '.tool_name' <<<"$input")
deny() { echo "guard: $1" >&2; exit 2; }
if [ "$tool" = Bash ]; then
  c=$(jq -r '.tool_input.command // empty' <<<"$input")
  grep -qE 'git push.*(--force|-f\b|\+[A-Za-z])' <<<"$c" && deny "no force push"
  grep -qE 'git push.*\bclaude/epic-goodall-vxb26a\b' <<<"$c" && deny "push to the main branch only through a pull request"
  grep -qE -- '--no-verify' <<<"$c" && deny "no --no-verify"
  grep -qE '/pulls/[0-9]+/merge|gh pr merge|auto_merge' <<<"$c" && deny "the managing session merges, not a step session"
  grep -qE 'git add .*(^|[ /])\.env($|[ .])' <<<"$c" && grep -vqE '\.env\.example' <<<"$c" && deny "no .env file is committed (SB-12)"
  exit 0
fi
f=$(jq -r '.tool_input.file_path // empty' <<<"$input")
case "$f" in
  */composer.lock|*/package-lock.json) deny "lock files change only through composer or npm" ;;
  */docs/progress.md)
    [ "$tool" = Write ] && deny "progress.md is append-only: use Edit to add at the end"
    old=$(jq -r '.tool_input.old_string // empty' <<<"$input"); new=$(jq -r '.tool_input.new_string // empty' <<<"$input")
    [ -n "$old" ] && [ "${new#"$old"}" = "$new" ] && deny "progress.md is append-only: the new text must start with the old text" ;;
esac
exit 0
```

```json
"PreToolUse": [
  { "matcher": "Bash|Edit|Write|MultiEdit", "hooks": [ { "type": "command", "command": "\"$CLAUDE_PROJECT_DIR\"/.claude/hooks/guard.sh", "timeout": 10 } ] }
]
```

**Risk.** Raises the bar; it can only refuse. A refusal of something legitimate (a step that must fix a typo in an old progress entry, which CLAUDE.md forbids anyway) is answered by the owner, not the child. Not run (needs `.claude/settings.json`); the patterns should be tried against a few real commands before it is taken.

**Saves.** Little time; it removes the class of mistakes the managing session would otherwise have to catch.

### 4.8 The two reviews in parallel (4–8 minutes a step; needs the owner)

**What it automates.** `/code-review` and `/ponytail-review` each read the same diff in their own subagent. Started together in one turn, the step waits for the slower one, not both; the fixes and the second `check.sh` follow both, as now.

**File.** `CLAUDE.md`, "Closing a step", item 2: "Run `/code-review` on the change, then `/ponytail-review`" → "Run `/code-review` and `/ponytail-review` on the change, in parallel subagents; fix what both find…". CLAUDE.md is the owner's file, so this is the owner's choice; the build-step skill of 4.2 should follow whichever wording holds.

**Risk.** Low: both reviews still run on the same change, and the test still runs after the fixes. What is lost is ponytail-review seeing code-review's fixes; today it reviews after the fixes only when the child happens to fix in between.

**Saves.** The shorter review's wall-clock, 4–8 min a step.

### 4.9 Decision numbers (1–2 minutes a step, and no renumbering)

**What it automates.** Children choose the next decision number by hand; two steps in flight can take the same number. A helper prints the next one, and `check-docs.py` refuses a repeated or skipped number, so a clash fails CI instead of reaching `docs/decisions.md`.

**Files.** `scripts/next-decision.sh` (new); `scripts/check-docs.py` (one check added).

```bash
#!/usr/bin/env bash
# Prints the next free decision number of docs/decisions.md (against the main branch too).
cd "$(dirname "$0")/.."
git fetch -q origin claude/epic-goodall-vxb26a 2>/dev/null || true
{ cat docs/decisions.md; git show origin/claude/epic-goodall-vxb26a:docs/decisions.md 2>/dev/null; } \
  | sed -nE 's/^\| ([0-9]+) \|.*/\1/p' | sort -n | tail -1 | awk '{print $1 + 1}'
```

```python
# scripts/check-docs.py, next to the other checks: decision numbers are 1..n, each once.
nums = [int(m.group(1)) for m in re.finditer(r'^\| (\d+) \|', (DOCS / 'decisions.md').read_text(), re.M)]
if nums != list(range(1, len(nums) + 1)):
    fail(f"decisions.md: numbers must run 1..{len(nums)} once each")
```

(The names `DOCS` and `fail` stand for whatever `check-docs.py` already uses; read it before adding.) If numbers were skipped on purpose in the past, the check becomes "each once" only.

**Risk.** Raises the bar. With two steps in flight, the helper can still give both the same number before either merges; the check then fails on the second PR after the first merges, which is the point. The managing session could also hand out the number in the prompt when it knows a step will take a decision.

### 4.10 context7 MCP server (0–2 minutes a step)

**What it automates.** Looking up current Laravel 12, Pest 3, Vitest, React 19, TanStack and Playwright API details without guessing from memory.

**File.** `.mcp.json` (new):

```json
{ "mcpServers": { "context7": { "type": "http", "url": "https://mcp.context7.com/mcp" } } }
```

**Risk.** It needs `mcp.context7.com` reachable from the environment (MCP hosts are allowed in this environment's network settings, but a project `.mcp.json` server should be checked once). It sends library names and questions, never repository content; no key is needed for its public tier. Low value next to the others, because the plan files already pin the choices; take it last, if at all.

## 5. Considered and not recommended

- **A Playwright MCP server.** Playwright, Chromium and the e2e support code are already here; a script (4.5) is repeatable and reviewable, a browsing session is not.
- **A MySQL MCP server.** `mysql` is installed and `dev-services.sh` sets it up; a server that can write to the database adds a way around `PostingService` for no gain.
- **A GitHub MCP server.** Only `gh api` REST works in these sessions; it already does what the steps need.
- **Pest in parallel (`php artisan test --parallel`).** `brianium/paratest` is installed, so it is tempting, but the local user `app` may only use `accounting` and `accounting_test` (parallel runs create `accounting_test_N`), and the race tests (`R07Test`, `FiscalYearsTest`, `PeriodsTest`) use `DatabaseTruncation` and two processes on purpose. It might halve `check.sh`, but it changes how the test layer runs, so it is a plan change for the owner, tried on a branch with ten clean runs, not an automation.
- **A Stop hook that runs `check.sh`.** Too slow for every stop, and the step already runs it at close.
- **Plugins.** The skills the project needs are vendored in `.claude/skills/`; a plugin would duplicate them at a version the repository does not pin.

## 6. How to take them

In this order, each in its own commit with the step code `automation-…`, each followed by `./scripts/check.sh`:

1. 4.1 (environment, by the owner's approval in the environment tool's prompt; no commit). The next child reports whether `vendor/` and gitleaks were there at start.
2. 4.3 and 4.7 together (`.claude/settings.json` and two hook files), then 4.6.
3. 4.4 (`scripts/test-guard.sh` and the subagent); the managing session runs it before each merge.
4. 4.2, written after 4.3–4.4 so it can name them.
5. 4.5 at the next screen step (PK-04-P4-04 or PK-05's first P4), tried by that step.
6. 4.9; 4.8 only if the owner agrees to the CLAUDE.md wording; 4.10 last.

Times in this session: one full `./scripts/check.sh` takes about 4 min 10 s here (Pest about 2 min 15 s of it), so a child that uses it as its inner loop instead of the step's own tests pays that each time. The cold setup of 4.1 takes 35 s; the same setup by hand took this session about 25 minutes, most of it the two failed Composer installs.

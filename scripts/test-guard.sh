#!/usr/bin/env bash
# Lists what a branch did to the tests, for the "no test was weakened" check before a merge.
# Usage: scripts/test-guard.sh [base] [head]
#   base defaults to origin/HEAD; head to the working tree (tracked files, committed or not).
#   For a merged pull request M: scripts/test-guard.sh M^1 M^2
# Prints removed assertions, new skips/todos/onlys, changed timeouts, deleted or renamed test files and changes
# to the check, CI and lint configuration. Exit 1 when any is found, so a reviewer reads and explains
# each line; 0 when there is none. It reads only, and replaces no reading of the diff.
set -euo pipefail
cd "$(dirname "$0")/.."
base=${1:-origin/HEAD}
mb=$(git merge-base "$base" "${2:-HEAD}")
range=("$mb" ${2:+"$2"})
paths=(backend/tests frontend/src frontend/e2e)
tests='(Test\.php|\.test\.tsx?|\.spec\.ts)$'
found=0
show() { if [ -n "$2" ]; then echo "== $1"; echo "$2"; found=1; fi; }

diff=$(git diff -U0 --no-renames "${range[@]}" -- "${paths[@]}" \
  | awk -v re="$tests" '/^\+\+\+ /{f=substr($2,3); keep=(f ~ re); next} /^--- /{next} keep && /^[-+]/{print f": "$0}')
# A line removed and added again unchanged in the same file (moved, re-indented) is not a removal.
# One addition answers one removal, so deleting one of several identical assertions is still listed;
# a deletion that an identical new line in the same file offsets is not (read the diff for that).
removed=$(awk '{t=$0; sub(/^[^:]+: [-+][[:space:]]*/, "", t); t=substr($0, 1, index($0, ": ")) t}
  /^[^:]+: \+/{a[t]++; next}
  {r[NR]=$0; k[NR]=t} END{for (i=1; i<=NR; i++) if (i in r) {if (a[k[i]] > 0) a[k[i]]--; else print r[i]}}' <<<"$diff")

show "assertions removed" "$(grep -E '^[^:]+: -.*(expect\(|->assert|assert[A-Z]|toBe|toEqual|toHave|toMatch|toThrow|toContain)' <<<"$removed" || true)"
show "skips, todos and onlys added" "$(grep -E '^[^:]+: \+.*(->skip[A-Za-z]*\(|->todo\(|->only\(\)|\btodo\(|\.skip(If)?\(|\.runIf\(|\.only\(|\.fixme\(|\.fails?\(|\bx(it|describe|test)\(|markTestSkipped|markTestIncomplete)' <<<"$diff" || true)"
show "timeouts removed or added" "$({ grep -iE '^[^:]+: -.*timeout' <<<"$removed"; grep -iE '^[^:]+: \+.*timeout' <<<"$diff"; } || true)"
show "test files deleted or renamed away" "$(git diff --name-only --no-renames --diff-filter=D "${range[@]}" -- "${paths[@]}" | grep -E "$tests" || true)"
show "check, CI, lint and test-support files changed" "$(git diff --name-only "${range[@]}" -- scripts .github/workflows .gitleaks.toml \
  backend/phpstan.neon backend/pint.json backend/phpunit.xml backend/tests/Pest.php backend/tests/TestCase.php backend/tests/Support frontend/src/test \
  frontend/package.json frontend/eslint.config.js frontend/eslint-rules 'frontend/tsconfig*.json' frontend/playwright.config.ts frontend/vite.config.ts)"
if [ "$found" = 0 ]; then echo "test-guard: no removed assertion, skip, timeout change or deleted test file"; fi
exit "$found"

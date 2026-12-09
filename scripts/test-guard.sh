#!/usr/bin/env bash
# Lists what a branch did to the tests, for the "no test was weakened" check before a merge.
# Usage: scripts/test-guard.sh [base] [head]
#   base defaults to origin/HEAD; head to the working tree (tracked files, committed or not).
#   For a merged pull request M: scripts/test-guard.sh M^1 M^2
# Prints removed assertions, new skips/todos/onlys, changed timeouts, deleted test files and changes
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

diff=$(git diff -U0 "${range[@]}" -- "${paths[@]}" \
  | awk -v re="$tests" '/^\+\+\+ /{f=substr($2,3); keep=(f ~ re); next} /^--- /{next} keep && /^[-+]/{print f": "$0}')
# A line removed and added again unchanged (moved, re-indented) is not a removal.
added=$(sed -nE 's/^[^:]+: \+[[:space:]]*//p' <<<"$diff" | sort -u)
removed=$(grep -E '^[^:]+: -' <<<"$diff" | while IFS= read -r l; do
  t=$(sed -E 's/^[^:]+: -[[:space:]]*//' <<<"$l"); grep -qxF -- "$t" <<<"$added" || echo "$l"; done || true)

show "assertions removed" "$(grep -E '^[^:]+: -.*(expect\(|->assert|assert[A-Z]|toBe|toEqual|toHave|toMatch|toThrow|toContain)' <<<"$removed" || true)"
show "skips, todos and onlys added" "$(grep -E '^[^:]+: \+.*(->skip\(|->todo\(|->only\(\)|\btodo\(|\.skip\(|\.only\(|\.fixme\(|markTestSkipped|markTestIncomplete)' <<<"$diff" || true)"
show "timeouts removed or added" "$({ grep -iE '^[^:]+: -.*timeout' <<<"$removed"; grep -iE '^[^:]+: \+.*timeout' <<<"$diff"; } || true)"
show "test files deleted" "$(git diff --name-only --diff-filter=D "${range[@]}" -- "${paths[@]}" | grep -E "$tests" || true)"
show "check, CI and lint config changed" "$(git diff --name-only "${range[@]}" -- scripts/check.sh scripts/test-guard.sh .github/workflows \
  backend/phpstan.neon backend/pint.json backend/phpunit.xml frontend/eslint.config.js frontend/playwright.config.ts frontend/vite.config.ts .gitleaks.toml)"
if [ "$found" = 0 ]; then echo "test-guard: no removed assertion, skip, timeout change or deleted test file"; fi
exit "$found"

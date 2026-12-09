#!/usr/bin/env bash
# SessionStart: start MySQL and Redis, set origin/HEAD for the review skills, and say what is ready.
# Cloud sessions only (the owner's machine is left alone); never fails a session; prints no secret.
[ "${CLAUDE_CODE_REMOTE:-}" = "true" ] || exit 0
cd "${CLAUDE_PROJECT_DIR:-.}" || exit 0
git symbolic-ref -q refs/remotes/origin/HEAD >/dev/null \
  || git remote set-head origin claude/epic-goodall-vxb26a >/dev/null 2>&1 || true
services=$(timeout 60 ./scripts/dev-services.sh 2>&1 | tail -1)
missing=()
[ -d backend/vendor ] || missing+=("backend/vendor (composer install: docs/review/automation/recommendations.md 4.1)")
if [ ! -f backend/.env ]; then missing+=("backend/.env (cp .env.example, key:generate, CHROMIUM_PATH=/opt/pw-browsers/chromium)")
elif [ ! -x "$(sed -n 's/^CHROMIUM_PATH=//p' backend/.env | tail -1)" ]; then
  missing+=("a Chromium at backend/.env's CHROMIUM_PATH (set /opt/pw-browsers/chromium, or the PDF tests fail)"); fi
[ -d frontend/node_modules ] || missing+=("frontend/node_modules (npm ci)")
[ "$(gitleaks version 2>/dev/null)" = "8.21.2" ] || missing+=("gitleaks 8.21.2")
echo "session-start: ${services:-dev-services.sh printed nothing}"
if [ ${#missing[@]} -eq 0 ]; then echo "session-start: ready for ./scripts/check.sh"
else printf 'session-start: missing %s\n' "${missing[@]}"; fi
exit 0

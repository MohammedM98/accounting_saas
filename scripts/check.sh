#!/usr/bin/env bash
# The one test command for every step. Runs every check that applies to what exists.
# Later packages add their checks here (PK-00 adds the backend and frontend suites).
set -euo pipefail
cd "$(dirname "$0")/.."

python3 scripts/check-docs.py
python3 scripts/scenario.py check
python3 scripts/build-plan-page.py --check

if [ -f backend/artisan ]; then
  (cd backend && vendor/bin/pint --test && vendor/bin/phpstan analyse --no-progress && php artisan test \
    && composer audit --no-interaction)
fi

if [ -f frontend/package.json ]; then
  (cd frontend && npm run lint && npm run typecheck && npm test -- --run && npm run build && npm audit --audit-level=high)
fi

# No .env file is ever committed, only the examples (SB-12; the scan below skips the local .env files).
if git ls-files | grep -E '(^|/)\.env(\.|$)' | grep -v -E '(^|/)\.env\.example$'; then
  echo "a .env file is tracked by git; remove it with git rm --cached" >&2
  exit 1
fi

# Secret scan (SB-12) on the working tree, untracked files included. CI installs this exact version.
GITLEAKS_VERSION=8.21.2
if [ "$(gitleaks version 2>/dev/null)" != "$GITLEAKS_VERSION" ]; then
  echo "gitleaks $GITLEAKS_VERSION is required (found: $(gitleaks version 2>/dev/null || echo none))" >&2
  exit 1
fi
gitleaks dir . --config .gitleaks.toml --redact --no-banner

echo "ALL CHECKS PASSED"

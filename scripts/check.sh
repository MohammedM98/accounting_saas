#!/usr/bin/env bash
# The one test command for every step. Runs every check that applies to what exists.
# Later packages add their checks here (PK-00 adds the backend and frontend suites).
set -euo pipefail
cd "$(dirname "$0")/.."

python3 scripts/check-docs.py
python3 scripts/scenario.py check
python3 scripts/build-plan-page.py --check

if [ -f backend/artisan ]; then
  (cd backend && vendor/bin/pint --test && vendor/bin/phpstan analyse --no-progress && php artisan test)
fi

if [ -f frontend/package.json ]; then
  (cd frontend && npm run lint && npm run typecheck && npm test -- --run)
fi

echo "ALL CHECKS PASSED"

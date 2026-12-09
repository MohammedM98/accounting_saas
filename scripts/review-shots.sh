#!/usr/bin/env bash
# Screenshots of one screen step for its review. Not a gate: check.sh and CI never run it.
# Usage: scripts/review-shots.sh <step code>     e.g. scripts/review-shots.sh PK-05-P4-02
#   Runs frontend/e2e-review/<step code>.review.ts (the step writes it; example.review.ts shows how)
#   on a fresh accounting_e2e database with the demo company, the backend on :8000 and the preview
#   build on :4173, at 1280 and 390, light and dark. The PNGs are reduced to 64 colours into
#   docs/review/<step code>/, or into REVIEW_OUT when it is set (a scratch folder for a trial run).
set -euo pipefail
cd "$(dirname "$0")/.."
step=${1:?usage: scripts/review-shots.sh <step code>}
[ -f "frontend/e2e-review/$step.review.ts" ] || { echo "write frontend/e2e-review/$step.review.ts first" >&2; exit 2; }
out=${REVIEW_OUT:-docs/review/$step}
# Only a database kept for these screenshots is emptied, never the dev database of backend/.env.
export DB_DATABASE=accounting_e2e DB_USERNAME=app DB_PASSWORD=app FRONTEND_URL=http://127.0.0.1:4173
case "$DB_DATABASE" in *_e2e) ;; *) echo "refusing a database not ending in _e2e" >&2; exit 2 ;; esac
if curl -s -o /dev/null http://127.0.0.1:8000; then echo "port 8000 is in use; stop that server first" >&2; exit 2; fi
./scripts/dev-services.sh >/dev/null
mysql -uroot -e "CREATE DATABASE IF NOT EXISTS accounting_e2e CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  GRANT ALL ON accounting_e2e.* TO 'app'@'localhost';"
(cd backend && php artisan migrate:fresh --seed --force -q && php artisan cache:clear -q)
log=$(mktemp)
(cd backend && exec php artisan serve --port=8000 >"$log" 2>&1) &
server=$!
trap 'kill $server 2>/dev/null; wait $server 2>/dev/null; rm -f "$log"' EXIT
curl -sSf --retry 30 --retry-connrefused --retry-delay 1 -o /dev/null http://127.0.0.1:8000/up
rm -rf "frontend/test-results/review/$step"
(cd frontend && REVIEW_STEP="$step" npx playwright test --config e2e-review/playwright.config.ts --trace off) \
  || { echo "review-shots: Playwright failed; backend log:" >&2; tail -20 "$log" >&2; exit 1; }
python3 - "frontend/test-results/review/$step" "$out" <<'PY'
import sys
from pathlib import Path
from PIL import Image
src, dst = Path(sys.argv[1]), Path(sys.argv[2])
dst.mkdir(parents=True, exist_ok=True)
files = sorted(src.glob('*.png'))
for p in files:
    Image.open(p).convert('RGB').quantize(colors=64, method=Image.Quantize.MEDIANCUT, dither=Image.Dither.NONE).save(dst / p.name, optimize=True)
print(f"review-shots: {len(files)} files in {dst}")
PY

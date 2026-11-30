#!/usr/bin/env bash
# The production-like Docker Compose stack (owner's decision 2): it stands in for staging until the
# owner rents a server. Files in deploy/compose/.
#
#   ./scripts/stack.sh up     build, start, migrate, wait for GET /up
#   ./scripts/stack.sh smoke  /up answers 200, every migration has run, the tables are listed,
#                             index.html carries the SB-10 headers
#   ./scripts/stack.sh down   stop it and remove its containers and volumes
#
# The web server listens on 127.0.0.1:${STACK_PORT:-8080}, Mailpit's inbox on 127.0.0.1:${STACK_MAIL_PORT:-8025}.
# No secret is in a committed file (SB-12): the first `up` writes a random APP_KEY and database
# passwords to the git-ignored deploy/compose/.env, which Compose reads.
set -euo pipefail
cd "$(dirname "$0")/.."
ROOT=$PWD
URL="http://127.0.0.1:${STACK_PORT:-8080}"

compose() { (cd "$ROOT/deploy/compose" && docker compose "$@"); }

secrets() {
  local file="$ROOT/deploy/compose/.env"
  [ -f "$file" ] && return
  umask 077
  {
    echo "APP_KEY=base64:$(openssl rand -base64 32)"
    echo "DB_PASSWORD=$(openssl rand -hex 24)"
    echo "DB_ROOT_PASSWORD=$(openssl rand -hex 24)"
  } > "$file"
}

wait_up() {
  for _ in $(seq 1 60); do
    curl -fsS -o /dev/null "$URL/up" 2>/dev/null && return
    sleep 2
  done
  echo "GET $URL/up did not answer 200 within 120 seconds" >&2
  return 1
}

case "${1:-}" in
  up)
    secrets
    compose build
    compose up -d --wait mysql redis
    compose run --rm --no-deps app php artisan migrate --force
    compose up -d --wait
    wait_up
    echo "stack up: $URL (mail: http://127.0.0.1:${STACK_MAIL_PORT:-8025})"
    ;;
  smoke)
    curl -fsS -o /dev/null "$URL/up" || { echo "smoke: GET $URL/up does not answer 200" >&2; exit 1; }
    echo "smoke: GET /up answers 200"
    status=$(compose exec -T app php artisan migrate:status --no-ansi)
    echo "$status"
    if grep -q Pending <<<"$status"; then echo "smoke: a migration has not run" >&2; exit 1; fi
    # Gate G2 reads the stack's tables here. The password stays in the container's environment.
    echo "smoke: the tables of the stack's database:"
    compose exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u accounting -N -e "SHOW TABLES" accounting'
    (cd backend && FRONTEND_URL="$URL" php artisan test --group=stack)
    echo "STACK SMOKE PASSED"
    ;;
  down)
    # Without the .env of `up` the secrets are not needed to remove what is left; the values only
    # satisfy Compose.
    [ -f "$ROOT/deploy/compose/.env" ] || export APP_KEY=- DB_PASSWORD=- DB_ROOT_PASSWORD=-
    compose down --volumes --remove-orphans
    ;;
  *)
    echo "usage: $0 up|smoke|down" >&2
    exit 2
    ;;
esac

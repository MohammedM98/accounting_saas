#!/usr/bin/env bash
# Start MySQL and Redis in a cloud session and create the local dev databases.
# Safe to run more than once. Local-only credentials: app / app.
set -euo pipefail
service mysql start >/dev/null 2>&1 || true
redis-cli ping >/dev/null 2>&1 || service redis-server start >/dev/null 2>&1 || true
for i in $(seq 1 30); do mysql -uroot -e 'select 1' >/dev/null 2>&1 && break; sleep 1; done
mysql -uroot <<'SQL'
CREATE DATABASE IF NOT EXISTS accounting CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS accounting_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'app'@'localhost' IDENTIFIED BY 'app';
GRANT ALL ON accounting.* TO 'app'@'localhost';
GRANT ALL ON accounting_test.* TO 'app'@'localhost';
SQL
echo "mysql: $(mysql -uapp -papp -N -e 'select version()' 2>/dev/null)  redis: $(redis-cli ping)"

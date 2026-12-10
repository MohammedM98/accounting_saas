# Staging server

Owner's decision 2: until the owner rents a server, the gates of PK-00 and PK-01 that say "on
staging" run on the production-like stack (`./scripts/stack.sh up`, `deploy/compose/`). A real
staging server is needed before the gates of PK-02 (`PK-02-P7-01` stops and reports it if it is
missing). No hosting provider is chosen on the owner's behalf.

`.github/workflows/deploy-staging.yml` deploys every push to the main branch once CI is green. While
the repository has no `STAGING_HOST` secret it ends with a notice and deploys nothing.

## What the server needs

The same pieces as the stack, installed on one Ubuntu 24.04 machine:

- PHP 8.3 FPM with `bcmath`, `intl`, `mbstring`, `pdo_mysql`, `redis`, `zip`, `opcache`, and in its `php.ini` `expose_php=Off`, `upload_max_filesize=6M` and `post_max_size=8M` (a 5 MB logo, SB-09, as on the stack); Composer is not needed (the workflow sends `vendor/`).
- MySQL 8.0 and Redis 7, listening on 127.0.0.1 only.
- nginx with `deploy/staging/nginx.conf` (replace `staging.example.com` with the server's name) and a TLS certificate from Let's Encrypt.
- Supervisor, the process manager production uses too (`PK-12-P3-04`), with two programs run as `www-data` and restarted on failure: the queue worker `php /var/www/accounting/backend/artisan queue:work --tries=3 --max-time=3600`, and the scheduler `php /var/www/accounting/backend/artisan schedule:work` (the nightly `books:check`, PK-10's hourly expiry, PK-11's daily prune). The workflow's `php artisan queue:restart` makes the worker pick up new code.
- Chromium for the PDFs (decision 80; `CHROMIUM_PATH` in `.env` if it is not at the default path), started by PHP as `www-data` inside its own sandbox: `CHROMIUM_NO_SANDBOX` is left unset (decision 84). Check it once by exporting the chart as PDF from S2-01.
- A deploy user (for example `deploy`) that owns `/var/www/accounting/backend` and `/var/www/accounting/frontend`, in the `www-data` group, with no sudo. `storage/` and `bootstrap/cache/` are writable by `www-data`.
- `/var/www/accounting/backend/.env`, written on the server by hand and never sent by the workflow: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://<host>`, a new `APP_KEY` (`php artisan key:generate --show`), the database user and password, `SESSION_SECURE_COOKIE=true`, and the mail settings of the mail provider the owner chooses.

## The repository secrets

Set by the owner in GitHub, Settings, Secrets and variables, Actions. Never in a file (SB-12).

| Secret | What it is |
| --- | --- |
| `STAGING_HOST` | The server's host name; the site answers on `https://STAGING_HOST` |
| `STAGING_USER` | The deploy user |
| `STAGING_SSH_KEY` | A private key made only for this workflow (`ssh-keygen -t ed25519`); its public half is in the deploy user's `~/.ssh/authorized_keys` |
| `STAGING_KNOWN_HOSTS` | The server's line for `known_hosts` (`ssh-keyscan <host>`, compared by hand with the key the provider shows), so the workflow never trusts an unknown server |

## What one run does

1. Waits for CI to pass on the main branch.
2. Builds the backend (`composer install --no-dev`) and the frontend with `VITE_SHOW_DEV_PAGES=1`.
3. Copies `backend/` (without `.env`, `storage/` and `tests/`) and `frontend/dist/` over SSH with `rsync`.
4. Runs `php artisan migrate --force`, caches the config, routes and events (the API has no views, so not `optimize`), and runs `php artisan queue:restart` on the server.
5. Calls `GET /up`, then runs `HeadersTest` › `SB-10 the frontend index.html carries the headers` against the staging address.

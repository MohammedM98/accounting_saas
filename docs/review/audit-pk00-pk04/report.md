# Whole-repository audit, PK-00 to PK-04-P4-03

Base: `claude/epic-goodall-vxb26a` at `db880e8`. Report only: no code, test or plan file was changed.

What this repo does: a multi-company Arabic accounting API (Laravel, `backend/`) and its right-to-left React screens (`frontend/`). So far it covers registration, sign-in, two-factor, users and roles, settings, branches, the audit log, the chart of accounts with its Excel and PDF export, currencies, exchange rates, fiscal years and period locking. Nothing posts journal entries yet (PK-05). Load assumed: many small companies on one server, a few users each, at the same time.

How it was done: `/ponytail-audit` and `/security-review` over the whole tree (`backend/`, `frontend/`, `scripts/`, `.github/`, `deploy/`), split into four read-only reviewers (auth and users; accounting, support, exports and migrations; frontend, CI, scripts and deploy; a security pass across everything). Each finding below was then checked against the code. CONFIRMED means the code path was traced, or proved with a throwaway test that was not committed. PLAUSIBLE means the code reads that way but the failure was not reproduced.

Overall: the core rules hold. No cross-company read or write, no missing ability check, no float on money, no formula injection and no secret in the repository was found. The findings are edge cases in sign-in hygiene, one broken screen behind the production headers, and CI hardening.

## Findings, most severe first

### 1. The two-factor QR code is blocked by the app's own Content-Security-Policy (medium, CONFIRMED)

- Where: `frontend/src/features/account/TwoFactorTab.tsx:193` renders the QR as `<img src="data:image/svg+xml;...">`. The policy says `img-src 'self'` in `deploy/compose/nginx.conf:12`, `deploy/staging/nginx.conf:26` and `backend/app/Support/Http/Middleware/SecurityHeaders.php:20`.
- What goes wrong: `'self'` does not allow `data:` images. Behind nginx (the stand-in stack, staging, later production) the browser refuses the image. The user sees the alt text, not a QR code.
- Scenario: a company turns on `require_two_factor`. Every user is sent to «حسابي» › التحقق الثنائي and must type the setup key into the phone by hand. A throwaway Playwright page with the same policy loaded the same kind of image with `naturalWidth = 0`, and Chromium logged "Refused to load the image".
- Why the tests miss it: `frontend/e2e/csp.spec.ts` applies the policy only to the `/dev/*` pages, and jsdom does not enforce CSP.
- Smallest fix: `img-src 'self' data:` in the three places (the PDF page already allows `data:` for its logo). Add the two-factor setup screen to `csp.spec.ts`.
- Step: a fix-up before `PK-04-P5-01`, or inside the `PK-04-P5-01` security walk.

### 2. A password reset link still works after the password is changed another way (medium, CONFIRMED)

- Where: only `PasswordResetService::reset()` deletes the `password_reset_tokens` row (`backend/app/Modules/Core/Services/PasswordResetService.php:73`). `AccountService::changePassword` (`backend/app/Modules/Core/Services/AccountService.php:41-52`) and `UserService::update` with a new password (`backend/app/Modules/Core/Services/UserService.php:78-83`) end the user's other sessions but leave the token.
- What goes wrong: someone who has read the reset email keeps a working link for up to 60 minutes after the real user has changed the password.
- Scenario: an attacker reads a user's reset email. The user notices and changes the password in «حسابي», so the attacker's sessions end. The attacker then posts the old token to `POST /api/v1/reset-password` and sets a password of their own. The same happens when an owner sets a new password for a user who has a link waiting. Proved with a throwaway Pest test (not committed): request a link, `AccountService::changePassword()`, then the old token on `POST /api/v1/reset-password` answered 200 and set the new password.
- Smallest fix: delete the user's `password_reset_tokens` row inside the same transaction in both places (`Password::broker()->getRepository()->delete($user)`). Add one test: request a link, change the password, the old token answers `reset_token_invalid`.
- Step: `PK-04-P5-01` security walk (SB-07, "a new place that changes access ends the affected sessions"), or a fix-up step in PK-02's area.

### 3. Accented or invisible-character variants of an email slip past the per-email limiters (medium, CONFIRMED)

- Where: the limiter keys use `Str::lower(email)` only (`backend/app/Providers/RateLimitServiceProvider.php:25-36`). The lookups use `where('email', …)` (`SignInService.php:51`, `PasswordResetService.php:45` and `:62`) on a `utf8mb4_unicode_ci` column, which treats `á` and `a` as equal and ignores soft hyphens.
- What goes wrong: each variant gets a fresh limiter key, yet the query finds the same user.
- Scenario: `POST /forgot-password` with `álice@x.com`, `àlice@x.com`, `âlice@x.com`, … gets past "3 per 15 minutes per email" (SB-05). Each one mails the real user a new link, cancels the last one, and sends the mail while holding that user's row lock. Only the 120-a-minute API limiter per IP is left. The login limiter is bypassed the same way, but the 5-failure lockout still caps password guessing there.
- Proved with a throwaway Pest test (not committed): seven `POST /api/v1/forgot-password` calls from one IP with `sami@`, `sámi@`, `sàmi@`, `sâmi@`, `sämi@`, `sãmi@` and `såmi@alamal.ps` all answered 200, and the one real user received 7 reset emails, where the limit is 3 per 15 minutes.
- Smallest fix: add the `ascii` rule to the email field of the login, forgot, reset, register and user forms, or give `users.email` and `password_reset_tokens.email` an `ascii_bin` or `utf8mb4_bin` collation. Add one test that a variant shares the limiter.
- Step: `PK-04-P5-01` security walk (SB-05).

### 4. The staging SSH private key stays on the runner while dev dependencies install and run (medium, CONFIRMED ordering, PLAUSIBLE exploit)

- Where: `.github/workflows/deploy-staging.yml:69-82` writes `~/.ssh/staging`. The last step (`:97-103`) runs `composer install` with dev packages, whose plugins and scripts run, and then `php artisan test --group=stack`.
- What goes wrong: any dev package, or a compromised version of one, runs code on a machine that holds a key to the staging server.
- Smallest fix: an `if: always()` step that runs `rm -f ~/.ssh/staging ~/.ssh/config` right after "Migrate and restart the queue worker", or move the header check to its own job without the key.
- Step: a fix-up to `.github/` (PK-00's CI), before staging holds real data (PK-12).

### 5. Third-party GitHub Actions are pinned by tag, not by commit (low, CONFIRMED)

- Where: `shivammathur/setup-php@v2` in `ci.yml`, `nightly.yml` and `deploy-staging.yml:50`; `actions/*@v4/@v5` throughout.
- What goes wrong: a moved or compromised tag runs in the deploy job, which holds `STAGING_HOST` and, later in the same job, the SSH key (finding 4).
- Smallest fix: pin each `uses:` to a full commit SHA, with the tag as a comment. Dependabot can keep the pins current.
- Step: same fix-up as finding 4.

### 6. Registration keeps another user's waiting two-factor sign-in in the session (low, CONFIRMED)

- Where: `backend/app/Modules/Core/Services/RegistrationService.php:52-55` calls `login()` and `regenerate()` but never `forget(SignInService::PENDING)`. `SignInService` (`:215`) does forget it, so the two sign-in paths disagree.
- Scenario: in one browser, user V passes the password step and waits for a code. The same browser then registers a new company as owner N. The `two-factor` limiter reads the waiting id first (`RateLimitServiceProvider.php:41`), so N's `POST /me/two-factor/confirm` tries are counted against V. After five, V gets 429 on V's own challenge.
- Smallest fix: `request()->session()->forget(SignInService::PENDING)` before `regenerate()` in `register()`.
- Step: `PK-04-P5-01` or a small fix-up.

### 7. A second owner can clear the registering owner's two-factor (low, CONFIRMED, owner's decision)

- Where: `UserService::resetTwoFactor` (`backend/app/Modules/Core/Services/UserService.php:131-148`) refuses only the caller's own row (decision 62). Decision 51 guards the founder's email, password, role and active state, but not two-factor.
- Scenario: a co-owner calls `DELETE /api/v1/users/{founder}/two-factor` as often as they like. The founder loses the second factor and is signed out each time. It is not a takeover, because the password is still needed.
- Smallest fix: refuse it with 409 `last_owner` when the target is `is_owner` and the caller is someone else, or record that the owner accepts it.
- Step: owner's decision, then a fix-up or `PK-04-P5-01`.

### 8. Deep account trees end in a 500 at level 256 (low, CONFIRMED by reading)

- Where: `accounts.level` is `unsignedTinyInteger` (`backend/database/migrations/2026_01_01_000404_create_accounts_table.php:23`). `AccountService::levelUnder()` returns `$parent->level + 1`, and `relevel()` adds one per depth (`backend/app/Modules/Accounting/Services/AccountService.php:142-155`). No rule caps the depth.
- Scenario: a parent at level 255 gets a child, or a subtree is moved so that its leaves pass 255. MySQL strict mode refuses the value and the user gets 500, not `invalid_parent`.
- Smallest fix: refuse a level above 255 with 422 `invalid_parent` in `levelUnder()` and before `relevel()`. A smaller depth cap could also go into V-02.
- Step: a fix-up in PK-04, or `PK-04-P5-01`.

### 9. Deleting a fiscal year can deadlock with creating one (low, PLAUSIBLE)

- Where: `FiscalYearService::create()` locks the company row first (`backend/app/Modules/Accounting/Services/FiscalYearService.php:89`). `delete()` (`:117-140`) starts with the year, its periods and its sequences, without the company lock.
- Scenario: two owners in one company, one deleting an empty year and one creating the next, at the same moment. The gap locks can cross, MySQL kills one side, and the user gets a 500.
- Smallest fix: `Tenant::query()->lockForUpdate()->findOrFail($this->context->id())` as the first line of `delete()`'s transaction, the same as `create()` and `AccountService`.
- Step: a fix-up in PK-04.

### 10. Staging files written by the deploy user may not be writable by PHP (low, PLAUSIBLE)

- Where: `.github/workflows/deploy-staging.yml:92` runs `migrate`, `config:cache`, `route:cache` and `event:cache` as the deploy user over SSH.
- Scenario: under the default umask 022, a file these commands create under `storage/` or `bootstrap/cache/` (for example the first `laravel.log`) belongs to the deploy user and is not writable by the group. PHP-FPM (`www-data`) then fails to write it.
- Smallest fix: run `umask 002 &&` first, or give `storage/` the setgid bit and a default ACL in `deploy/staging/README.md`.
- Step: PK-12 (staging and production server setup).

## Lean (should fix, no behaviour change)

### 11. The Arabic-Indic to Western digit conversion is written four times (CONFIRMED)

- Where: `frontend/src/components/shared/money-input.tsx:34`, `frontend/src/components/shared/date-input.tsx:76`, `frontend/src/features/currencies/schema.ts:12` and `frontend/src/features/auth/two-factor/schema.ts:15`. All four use the same regex and `charCodeAt(0) & 0xf`.
- Fix: one `westernDigits()` in `frontend/src/lib/`, used by all four. Each copy is a place where a fix can be forgotten.
- Step: the next frontend step that touches one of these files.

### 12. A second toast system, and about 15 UI-kit components that only the dev gallery uses (CONFIRMED)

- Toasts: `frontend/src/components/ui/notification-provider.tsx` and `hooks/use-notification.ts` are imported only by `frontend/src/app/dev/UiGallery.tsx`. The app's toasts use `components/shared/toast.tsx`.
- Components: digit-input, command-menu, color-picker, slider, fancy-button, social-button, the steppers, progress-circle, kbd, accordion and others have no production import. Through them, `react-otp-input`, `cmdk`, `react-aria-components`, `@radix-ui/react-slider` and `@radix-ui/react-accordion` reach only the gallery.
- This may be on purpose, since the gallery shows the whole kit (`components/ui/CHANGES.md`). If not, deleting them removes five dependencies.
- Step: owner's call. `PK-04-P5-*` audit, or the last UI step of PK-12.

## Already known

These came up in the audit but are already recorded as owner points or deferred by the plan, so they are not new findings:

- Each PDF export starts a whole Chromium under only the 120-a-minute API limiter: point 24 (أ) of `docs/ar/packages-PK-04.md`, left to PK-12. SB-05's "export 5 a day per company" is the PK-11 data export (`docs/packages/PK-11.md`, `POST /api/v1/data-exports`), not the chart export, so there is no SB-05 gap today.
- Chromium's child processes after a timeout: point 24 (ب) of `docs/ar/packages-PK-04.md`.
- A half-written Excel file when the stream fails: point 24 (د) of `docs/ar/packages-PK-04.md`.
- `trustProxies` is not set, so the per-IP limiters see the proxy's address: point 4 at line 390 of `docs/ar/packages-PK-01.md`, and `docs/progress.md`, left to PK-12.
- `--no-sandbox` only where `CHROMIUM_NO_SANDBOX` is set: decision 84.
- `SESSION_SECURE_COOKIE=false` only in the local HTTP stack (`deploy/compose/stack.env`); the staging README requires `true`.
- A locked account answers 429 `account_locked` and so shows that the email exists: required by SB-07.
- V-03 (an account with posted lines keeps its nature), V-09 (base currency fixed after the first entry) and the `exported` audit row: deferred to PK-05 and PK-11 by `docs/rules.md` and `docs/packages/PK-03.md`.
- Exchange rates can be deleted (R-06, lines keep their own rate), and a fiscal year with no number given and no locked period can be deleted (decision 86).
- Font set B (`@fontsource/noto-sans*`) still ships, as `PK-00-P4-12` notes.

## Checked and sound

- Tenant isolation: every company model uses `BelongsToTenant`. `TenantBuilder` refuses upsert, joins in writes, raw values and any write to `tenant_id`. The only `withoutGlobalScope` is `User::forSignIn()`, and every caller passes the user's own id or the signed-in email. Every `exists` and `unique` rule names `tenant_id` or goes through `TenantRules`; the platform-wide email (V-32) is deliberate. Every foreign key is composite `(tenant_id, x)`, and route bindings resolve inside the company.
- Authorization: every controller action authorizes through a policy ability, never a role name. The founder is protected by V-32 and decision 51, and the caller's own row by decision 62.
- Mass assignment: `$fillable` leaves out `tenant_id`, `is_owner`, `is_platform_owner` and the two-factor columns; the settings form refuses keys it does not list.
- Sessions and two-factor: the session is regenerated at every sign-in. The pending two-factor state is bound to the password hash and lasts 5 minutes. TOTP steps cannot be replayed, and recovery codes are used up under a row lock. A password change, a reset, switching a user off and an owner's two-factor reset all end sessions. Bearer tokens are off. CORS allows one origin.
- Money: bcmath strings at scale 4 for amounts and 8 for rates. No float, `round()` or `number_format` on money in PHP; no `parseFloat`, `Number()` or `toFixed` on amounts in the screens; the ESLint money rule is on.
- Exports: every XLSX cell is a `StringCell`, so `=`, `+`, `-` and `@` stay text. The PDF is escaped Blade under a `default-src 'none'` CSP, and Chromium runs off the network with a fresh profile and a time limit.
- Uploads: PNG or JPEG detected from content, 5 MB, private disk, random name, served through an authorized route.
- CI: `permissions: contents: read` everywhere; no `pull_request_target`; no `${{ github.event.* }}` in `run:`; deploy only after a CI run on a push; gitleaks pinned with its checksum; no committed secrets or `.env`.

## Not checked

- No load test. The Chromium concurrency risk is from reading the code.
- Finding 8 was not run against 256 nested accounts. Findings 4, 5, 9 and 10 were not reproduced, since they need a compromised package, a real race or the staging server.
- The Trade, Reports and Platform modules are empty, so the platform-owner middleware of SB-01 does not exist yet.
- The frontend's UI and accessibility were not reviewed; this audit covers logic and security.

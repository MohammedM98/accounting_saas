# Progress log

The project's memory between sessions (rule in `CLAUDE.md`, "Progress log"). Read the last entries before starting a step. Append one entry when a step finishes, or when a session stops before finishing. Never rewrite an entry.

Entry format:

```
### <step code> — <short name>
- Date: dd/mm/yyyy · Branch: <branch> · PR: #<n>
- Built: <what exists now that did not before>
- Test: <check.sh result, test counts, CI jobs>
- Review: <what /code-review and /ponytail-review found and what was fixed>
- Open: <points for the owner, decisions taken under delegation, items left>
- Next: <the next step code>
```

## State on 3 December 2026 (seed entry)

- **Plan (ST-00 to ST-09):** done. The owner's answers are in `docs/decisions.md`; decisions taken under the owner's delegation are marked there (45 so far).
- **PK-00 Foundation:** 33 of 34 steps merged (PRs #4 to #37). All seven gates passed on commit `e3bcdaf6757eefb2409c78d8609c67baefc4e647`; `/security-review` had no finding; `ponytail-audit` found 5 issues, all fixed. The record is in section 5 of `docs/packages/PK-00.md`. Design approved under the owner's delegation on 30/11/2026: accent ink teal `#1a7569`, typeface IBM Plex Sans Arabic.
- **Open on PK-00:** `PK-00-P8-01` is not ticked because the tag `pk-00` is not on GitHub. Cloud sessions cannot create it (the proxy refuses tag pushes and the refs API). The owner places it by hand on `e3bcdaf…`; the next session that sees the tag ticks `PK-00-P8-01` in a separate commit.
- **PK-01 Companies and sign-in:** `PK-01-P1-01` (contract checked against PK-00's code, SB-05 limits) merged as #38; `PK-01-P2-01` (tables `tenants`, `currencies`) merged as #39; `PK-01-P2-02` in progress.
- **Pace (decision 1):** PK-00 took 4 working days against 1 planned week, about 8.5 steps per working day. The calendar is re-planned after PK-01.
- **Environment notes for every session:** GitHub MCP tools are retired, use `gh api` REST; Composer zips are built from git at the `composer.lock` refs; the app Docker image cannot be built in a session, the CI `stack` job runs the stack; gitleaks 8.21.2 is installed with its checksum checked; CI runs can start several minutes late.
- **Owner to-do:** place the `pk-00` tag; make `checks` and `stack` required checks of the main branch; rent the staging server before PK-02's gates.

### PK-01-P2-02 — Tables branches, users, sessions, password_reset_tokens
- Date: 03/12/2026 · Branch: PK-01-P2-02-users-branches · PR: #41
- Built: migrations 000103 to 000106 as database section 3 gives them (`branches` with `default_marker`; `users` with the unique email, the composite key `(tenant_id, branch_id)` to `branches` and the platform-owner checks; `sessions` and `password_reset_tokens` in Laravel's shape); `Branch` and `User` models on `BelongsToTenant` (lower-case email, hashed password, encrypted two-factor columns, secrets hidden, `User::forSignIn()` the one scope bypass); `BranchFactory`, `UserFactory`; `HealthTest` lists the six PK-01 tables.
- Test: tests seen failing first (8 of 13). `./scripts/check.sh` ALL CHECKS PASSED (119 Pest tests on MySQL, 205 Vitest tests, gitleaks clean). `SHOW CREATE TABLE` of the four tables matches database.md; deleting a branch a user points at fails with MySQL error 1451. CI `checks` and `stack` green.
- Review: /code-review found that MySQL skips the composite key while `tenant_id` is NULL, so the platform owner could point at any branch; plan changed first (database.md, step Does), then the check `is_platform_owner = 0 OR branch_id IS NULL` with its test. /ponytail-review: the database tests now expect the named check or key message. Also fixed: the secrets-serialisation test checks each value separately (Pest's `not->toContain(a, b)` passes if one is missing).
- Open: the platform-owner row cannot be saved through the model, so it is inserted directly (tests now, PK-10 later); `two_factor_confirmed_at` is hidden too (safest reading); `forSignIn()` bulk writes are limited by the contract, not the code (P3 steps); `config/auth.php` still names `App\Models\User` (P3-01); `asCompany()` is copied in three test files. The `pk-00` tag is still for the owner.
- Next: PK-01-P3-01

### PK-01-P3-01 — Every request inside its company: sign-in, company status, cookies and CORS
- Date: 03/12/2026 · Branch: PK-01-P3-01-tenant-requests · PR: #42
- Built: `routes/api.php` and `Support\PublicRoutes` (the group's middleware and the SB-01 public list, checked against rules.md; the list's routes run without sign-in and without a company); `SetTenantContext` (cleared for the platform owner) and `EnsureCompanyActive` (403 `company_blocked`, session ended) placed before `SubstituteBindings` by the priority list, so another company's id in the path is a 404; `TenantRules::exists()`/`unique()`; `TenantUserProvider` (all reads and writes through `User::forSignIn()`, by the user's own id; a switched-off user is not read) as the `tenant` provider of `config/auth.php`, registered in `AppServiceProvider`; `config/cors.php` and Sanctum's stateful domain from `FRONTEND_URL` (blank or unset: `APP_URL`); `statefulApi()`, guest redirect off; Sanctum reads no bearer token; `RateLimitServiceProvider` with `api` (120 a minute per user). `Core/routes.php` is empty until P3-02.
- Test: tests seen failing first (18 of 62). `./scripts/check.sh` ALL CHECKS PASSED: 141 Pest tests on MySQL (AuthenticationTest walks every route as a guest, JSON and HTML; SessionTest drives real cookies with CSRF switched on; TenantRulesTest, TenantUserProviderTest, RateLimitTest `api`, ConfigTest for CORS and Sanctum from the environment), 205 Vitest, gitleaks clean. Mutation checks: removing the guest-redirect switch-off or the priority lines fails AuthenticationTest. CI `checks` and `stack` on PR #42.
- Review: /code-review found 5; fixed 4 with tests (a switched-off user came back by remember-me; closure credentials; blank `FRONTEND_URL`; public routes took the company of a stale session). /ponytail-review: Ship, one nit (a double type check) fixed.
- Open: plan changed first (Files line gains `AppServiceProvider.php` and `.env.example`). Decisions under delegation: bearer tokens never read (401, not the 500 of a missing token table); a switched-off user is not read from the session. The platform owner on a company route that touches company data gets 500 (fails closed), left for PK-02/PK-10 to define which routes the owner may call. `FRONTEND_URL` must be written without a default port. The `pk-00` tag is still for the owner.
- Next: PK-01-P3-02

### PK-01-P3-02 — Registration: POST /api/v1/register
- Date: 03/12/2026 · Branch: PK-01-P3-02-register · PR: see the pull request of this branch
- Built: `RegistrationService::register` (one transaction: the company, then as that company the currencies ILS 2, USD 2, JOD 3 with the chosen one as base, the default branch `MAIN`, the owner with `is_owner = 1` on that branch, then every invokable part of `config/registration.php`, empty now; signs the owner in; queues `VerifyEmail` after the commit, a failure to queue reported, not answered); `RegisterRequest`, `RegisterController`, `RegisteredResource` (201); `PasswordRule` (`password_weak`; `uncompromised()` in production) and `UniqueEmail` (`email_taken`, platform-wide, through the presence verifier); a race on the email key answers `email_taken`; the `register` limiter (5 an hour per IP); `lang/ar/seed.php`, `lang/ar/mail.php`; `User` gains `Notifiable` and the `tenant` relation.
- Test: tests seen failing first (22 of 22). `./scripts/check.sh` ALL CHECKS PASSED: 163 Pest tests on MySQL (RegistrationTest: the seven examples by name, unlisted fields ignored, validation edges, no-session client, breached password in production, email failure still 201; RegistrationServiceTest: no row when a part fails, parts in the same transaction as the company, email only after commit with a signed 60-minute link, the email-key race), 205 Vitest, gitleaks clean. Mutation check: without the `rescue` around the email the 201 test fails.
- Review: /code-review found 6; fixed 2 with a test (a failure to queue the email turned a stored registration into a 500; the sign-in moved from the controller into the service, C3); the rest are owner points or explained in code (the notification carries the User, restored without scopes). /ponytail-review: Ship; one nit (a test of a config value) removed.
- Open: plan changed first (Files line gains `Core/routes.php`, `UniqueEmail.php`, `User.php`, `lang/ar/mail.php`). Decisions under delegation: the `register` limiter counts every attempt, not only successes; the owner gets the default branch as `branch_id`; until PK-01-P3-04 adds the route named `verification.verify`, the queued email fails in the worker (reported; registration succeeds); bcrypt reads only the first 72 bytes and SB-07 names no maximum; Laravel's fixed mail-template lines are still English. The `pk-00` tag is still for the owner.
- Next: PK-01-P3-03

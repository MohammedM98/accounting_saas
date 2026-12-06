# Owner decisions (29 November 2026)

The owner delegated the answers to the open questions of `docs/plan-review.md` ("choose the best standards; everything can be changed later"). These are the answers. Numbers follow `docs/ar/plan-review.md`. Questions 26 to 44 are the accountant's: the answers below are the working defaults until the accountant reviews them in weeks 4, 7 and 14; any change then goes through the plan first.

## Owner questions

| # | Question | Decision |
| --- | --- | --- |
| 1 | Calendar | **(d) Measure, then decide.** Build PK-00 and PK-01 (48 steps), count finished steps per working day, and re-plan the calendar at that pace before PK-02. Scope is unchanged. |
| 2 | Staging server and providers | **Changed from the default.** Until the owner rents a server, the PK-00 and PK-01 gates that say "on staging" run against a production-like Docker Compose stack (same PHP, MySQL 8, Redis and built frontend) started in CI and in the session, so PK-00 can close. A real staging server is required before PK-02's gates; its absence is then a blocker reported to the owner. No provider is chosen on the owner's behalf: `PK-12-P1-01` waits for the owner's choice. |
| 3 | Password change in a read-only company | **Changed: allow it.** V-33 exempts the owner's own account routes for password, two-factor and sessions (`/api/v1/me/password`, `/api/v1/me/two-factor`, `/api/v1/me/sessions`). Security must not depend on paying. |
| 4 | Data entry approves invoices and posts vouchers | **Yes** (default). |
| 5 | Who reverses a voucher | **Changed: a separate ability `vouchers.reverse`** for owner and accountant only. Reversing money is a control action and should not sit with data entry. |
| 6 | Two-factor enforced on the server | **Changed: yes.** When the company setting `require_two_factor` is on, a middleware refuses every company route except sign-out and two-factor setup for a user without confirmed two-factor (code `two_factor_required`, 403). |
| 7 | Specific error codes instead of `validation_failed` | Default: keep `validation_failed` with the field name and an Arabic message. |
| 8 | `server_error` code for 500 | Default: no code, a generic Arabic message, no detail leaves the server. |
| 9 | Draft state for cheques | Default: no; cheques travel with the post call, with the unsaved-changes warning. |
| 10 | Paths with no flow in v1 | Default: out of v1; handled by a new receipt voucher or a manual entry. |
| 11 | Receivable lines without a partner | Default: listed by `trade:partnerless-lines`, corrected by the owner. |
| 12 | Order of release when a cheque bounces | Default: the unallocated part first, then the last allocation backwards. |
| 13 | Opening-balance file | Default: the file balances by itself; no line is added. |
| 14 | Small rule readings | Default: as written. |
| 15 | Default limits | Default: as written. |
| 16 | Database readings | Default: as written (composite company keys, `is_current`, `released_amount`, original line on returns). |
| 17 | Chart library | Recharts. |
| 18 | Speed targets | Default: 2 s per year report, 1.5 s dashboard, on 200,000 lines; measured and recorded. |
| 19 | Dark-mode switch | Default: no switch in v1; tokens keep dark ready. |
| 20 | Platform | Default: one platform owner created by a command; no online payment; price changes apply from the next renewal. |
| 21 | Legal pages, guide, support | Default: static pages; still 56 screens. |
| 22 | When production changes | Default: staging on every merge, production only on a version tag. |
| 23 | Export and import | Default: as written. |
| 24 | `frontend-design` skill | **Keep it.** It is an enabled plugin skill named `frontend-design:frontend-design`; `CLAUDE.md` names it that way. |
| 25 | Trial balance at milestone M2 | Default: no trial-balance screen before PK-09; in week 7 the accountant sees tree balances, the ledger and `books:check`. |

## Accountant questions (working defaults)

| # | Question | Working default |
| --- | --- | --- |
| 26 | Bank group in the seeded chart | **Changed: add group `1110` "البنوك"** to the seeded chart, empty, so every company has the place for its banks (the scenario already uses it). |
| 27 | One account each for FX and rounding | As written (`4201`, `5302`). |
| 28 | Purchases as an expense | As written (`5101`). |
| 29 | Period names | Levantine month names. |
| 30 | Glossary | As written. |
| 31 | Automatic entries | As written; reviewed on paper in week 7. |
| 32 | Returns | As written. |
| 33 | FX only on allocation | As written. |
| 34 | FX line takes the whole base difference | As written. |
| 35 | 0.05 rounding tolerance | As written. |
| 36 | Reversal copies base amounts | As written. |
| 37 | Cash box never below zero | As written. |
| 38 | Year close | As written. |
| 39 | Manual entries never touch cheque accounts | As written. |
| 40 | VAT 16% | As written. |
| 41 | Printed invoice title | **Changed: "فاتورة ضريبية"** with both tax numbers, and the total also in Arabic words. It costs one helper and is the safer reading of tax practice; the accountant confirms. |
| 42 | VAT return boxes | As written; the accountant may add boxes in week 14. |
| 43 | Statement shapes | As written. |
| 44 | Arabic error wording | As written. |

## Decisions taken under delegation

The owner delegated every open decision to the parent session (30 November 2026: "أعطيك الإذن بالإجابة عني واختيار أفضل المعايير. يمكن تغيير كل الأشياء لاحقا. أكمل العمل.") and asked not to be asked again. These were taken under that delegation; the owner may change any of them.

| # | Question | Decision |
| --- | --- | --- |
| 45 | Who reads the print header (point أ of `PK-00-P4-19` in `docs/ar/packages-PK-00.md`) | `GET /api/v1/settings` stays `settings.manage` only. `GET /api/v1/me` gains a read-only `company_header` (`name`, `legal_name`, `tax_number`, `address`, `phone`, `email`, `has_logo`) for every signed-in user of the company, and `GET /api/v1/settings/logo` is readable by every signed-in user of the company, so data entry, the accountant and the viewer print the seller's tax number that decision 41 needs. Written into screens S1-06 and S1-12 (point 20), the print parts of S2-07 and S3-09, `docs/ui-prompts.md` (`PrintLayout`), `PK-01-P3-04` (name, legal name, tax number) and `PK-03-P3-04` and `PK-03-P4-02` (the settings part, and `PrintLayout` moved to `/me`). |
| 46 | A bad or expired email-verification link (point 22.1 of `docs/ar/packages-PK-01.md`, `PK-01-P3-04`) | The link never answers JSON in the browser. On success it still redirects to `<frontend>/?verified=1`; a bad or expired signature, an id that is no user, or a hash that is not of the user's current email redirects to `<frontend>/?verified=0` and writes nothing. S1-01 shows a clear Arabic notice for each (verified; the link was not used, sign in and send a new one from the banner). Written into screens S1-01 and S1-06 and the contract and `PK-01-P4-01` of `docs/packages/PK-01.md`, built in `PK-01-P4-01`. |
| 47 | The lockout after a lock ends (point 29.1 of `docs/ar/packages-PK-01.md`, `PK-01-P7-01`'s audit) | When a lock ends, the count of failed sign-ins starts again from zero, so one wrong password after a lock no longer locks the account again (otherwise anyone who knows an owner's email keeps them out with one try every 15 minutes). Five failures in a row still lock for 15 minutes; a successful sign-in still resets the count. This raises the cost of a deliberate lockout from 1 to 5 tries every 15 minutes; it does not stop it, which needs another design (for example a lock by IP as well as by account), a point for the owner, not scope. Written into SB-07 of `docs/rules.md` by `PK-01-P8-01`; built in `PK-02-P3-05` (`SignInService`). |
| 48 | Passwords longer than 72 bytes (point 29.2 of `docs/ar/packages-PK-01.md`, raised in `PK-01-P3-02`) | bcrypt reads only the first 72 bytes and cuts the rest silently, so a password longer than 72 bytes (UTF-8; an Arabic letter is 2 bytes) is refused with 422 `password_weak` on the password field, with its own message beside the code's usual one: «كلمة المرور طويلة جداً، الحد 72 حرفاً إنجليزياً أو 36 حرفاً عربياً». Written into SB-07 of `docs/rules.md` by `PK-01-P8-01`; built in `PK-02-P3-05` (the shared `PasswordRule`, every form that sets a password). |
| 49 | What the two-factor limiter counts by (`PK-02-P1-01`, checking the contract of PK-02 against PK-01's code) | The two-factor code is limited to 5 tries a minute **per user**, not per session: on the sign-in challenge the user waiting in the session, on the confirm route the signed-in user. Counted per session, someone who has the password opens a new session with each sign-in and gets 5 more codes each time (the sign-in limiter allows 5 a minute per email and IP, so 25 codes a minute from one address and more from many); counted per user, the codes are 5 a minute whatever the number of sessions or addresses. The cost: someone who has the password can keep the real user's own code tries busy for a minute at a time, which the password already lets them do through the lockout. A wrong code at sign-in also counts as a failed sign-in, so five wrong codes in a row lock the account for 15 minutes (SB-07): that brings guessing down to 5 codes every 15 minutes, about a 0.15% chance a day for someone who holds the password. It does not reach zero; the security event of every wrong code (SB-11, PK-03) lets the owner see it. Written into SB-05 of `docs/rules.md` and S1-05 by `PK-02-P1-01`; built in `PK-02-P3-04`. |
| 50 | How a later change to the role matrix reaches the companies already registered (`PK-02-P2-01`, raised by /code-review) | PK-02's migration seeds the existing companies from `config/abilities.php` as it stands when the migration runs (section 1 of `docs/packages/PK-02.md`), not from a copy frozen at PK-02. So a database that runs PK-02's migration and a later matrix migration in one deploy already has the later rows when the later migration runs. A later matrix change therefore comes with its own migration that writes its `permissions` rows with `insertOrIgnore` (the unique key `(tenant_id, role_id, ability)` skips a row already there) and deletes a removed ability by name; it never inserts blindly. Written into the comment of `backend/config/abilities.php` by `PK-02-P2-01`. |
| 51 | Who may change the registering owner's email or password (`PK-02-P3-02`, raised by /ponytail-review) | Only the registering owner, on their own row. V-32 keeps the founder's role and active state; a second owner who could set the founder's email or password could take over the founder's sign-in and password reset, so `PUT /api/v1/users/{id}` on the registering owner from anyone else answers 409 `last_owner` when the email or the password changes. Name, phone and branch stay editable by any holder of `users.manage`. |
| 52 | Whether every reset try counts toward the reset limiter (`PK-02-P3-03`, raised by /code-review) | Yes. Every `POST /api/v1/reset-password` counts toward 3 per 15 minutes per email and IP, including a try refused for a weak password or a confirmation that does not match, because the limiter runs before validation and counts by route, as every limiter of SB-05 does. S1-04 checks the password rule in the browser before it sends, so a user rarely spends a try on it; one who does waits up to 15 minutes, and the 60-minute link may run out, in which case they ask for a new one. Counting only token refusals would need a second, hand-made limiter; not worth it for version 1. |
| 53 | Whether the right password resets the failure count when two-factor is on (`PK-02-P3-04`, the contract against acceptance example "five wrong codes from five sessions" and decision 49) | No. With two-factor on, the right password alone is half a sign-in: it keeps the pending user and leaves `failed_login_count` as it is; the count goes back to zero only when the challenge succeeds. Otherwise someone who holds the password resets the count with each new sign-in and the five wrong codes never lock the account, so guessing would be bounded by the limiter alone (5 a minute, not 5 every 15 minutes as decision 49 counts). The cost: a user who mistypes the password four times and then the code once is locked for 15 minutes, as with five wrong passwords. Without two-factor the right password still resets the count. Written into the contract of `docs/packages/PK-02.md` (the `POST /api/v1/login` row and `SignInService`) by `PK-02-P3-04`. |
| 54 | Whether a wrong current password on the own-account routes counts toward the lock (`PK-02-P3-04`, raised by /ponytail-review) | Yes. New recovery codes, turning two-factor off and the password change (`PK-02-P3-05`) ask for the current password (the `CurrentPassword` rule). A wrong one counts as a failed sign-in (`failed_login_count`), so five in a row lock the account for 15 minutes as SB-07 does, and while locked these routes answer 429 `account_locked` before checking it. Otherwise someone holding a stolen session cookie could try about 120 passwords a minute under the `api` limiter, find the password, turn two-factor off and change the password, turning a session that would expire into a lasting takeover. The cost: a user who mistypes the current password five times is locked out of new sign-ins for 15 minutes; the session they are in keeps working. Written into the contract of `docs/packages/PK-02.md` by `PK-02-P3-04`. |
| 55 | Whether turning two-factor on asks for the current password (`PK-02-P3-04`, raised by /code-review) | Yes, on `POST /api/v1/me/two-factor`, the start of the setup, as new recovery codes and turning it off already do (S1-07). Otherwise someone holding a stolen session of a user with two-factor off enrols their own authenticator app, and the real user's next sign-in asks for a code only the thief has; only an owner's reset brings the user back. A wrong password counts toward the lock (decision 54). The confirm step needs no password: it follows a start the password already allowed. Written into the contract of `docs/packages/PK-02.md` and S1-07 (layout, fields, API) by `PK-02-P3-04`; the screen step `PK-02-P4-05` builds the field. |
| 56 | How S1-05 knows that a pending sign-in exists (`PK-02-P4-03`, S1-05 "Without one, the user is sent to S1-01", with no API that answers it) | S1-01 opens S1-05 with `{ pending: true }` in the browser's history state (never the address), after `POST /api/v1/login` answered `two_factor: true`; S1-05 opened without it (typed, bookmarked, another tab) goes to S1-01 at once and sends nothing. A reload keeps the state, so the user is not sent back only for reloading. The history state proves nothing to the server: the session's pending sign-in stays the only check, and a challenge sent after it has expired, ended or never existed answers 401, which takes the user to S1-01 with the notice "انتهت مهلة رمز التحقق، سجّل الدخول من جديد" and keeps the page to return to. No new endpoint is added to ask whether a sign-in is pending; the cost is that a state left from an older sign-in shows the form once more before its first code is refused with that notice. Built in `PK-02-P4-03`. |

## What changes in the plan files

Decisions 2, 3, 5, 6, 24, 26 and 41 change the plan. Step `ST-09` applied them to the files that own them and to every file that repeats them, with `./scripts/check.sh` passing, before `PK-00-P1-01` starts. The readings it took where a decision was silent are in [the Arabic summary](ar/decisions.md), section "ملاحظات التطبيق".

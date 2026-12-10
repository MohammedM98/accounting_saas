<?php

/*
| The only exceptions to the scans of tests/Arch (docs/tests.md section 5). Empty in PK-00;
| PK-01 reviews it and every line added later needs the owner's review in its pull request.
|
| Shape: 'path from backend/' => ['what the scan prints' => ['why it is safe', ...]]. Each reason
| excuses one finding of that kind in that file; one more finding fails the test again. Example:
| 'app/Modules/Platform/Models/Subscription.php' => ['withoutGlobalScopes' => ['forPlatform(), PK-10']].
|
| Reviewed in PK-01-P1-01 (docs/packages/PK-01.md, section 1): one line, User::forSignIn().
| PK-02-P3-02 adds SessionTerminator's sessions table, for the owner's review in its pull request.
| PK-02-P3-03 adds PasswordResetService's read of password_reset_tokens, for the same review.
| PK-03-P2-02 adds AuditLog::writeWithoutCompany(), the one write without a company, for the same review.
| PK-10-P2-01 adds Subscription::forPlatform(), the platform owner's read of every company, for the same review.
| PK-10-P3-04 adds a caller of User::forSignIn(): the platform owner's email for the renewal request, for the same review.
| PK-10-P3-05 adds CreatePlatformOwner's insert of the one platform owner and its callers of User::forSignIn(), for the same review.
| PK-10-P3-06 adds User::forPlatform(), Branch::forPlatform() and AuditLog::forPlatform(), the platform owner's reads of every company, for the same review.
| PK-10-P3-08 adds a caller of User::forPlatform() and Branch::forPlatform(): PlanService's over_limit_count, for the same review.
| PK-05-P3-12 adds BooksCheck's read of the invariant queries across companies, for the same review.
*/

return [
    'app/Modules/Core/Models/User.php' => ['withoutGlobalScope' => [
        "User::forSignIn() drops only the 'tenant' scope: a user is read before the company is known, by "
        .'id and by remember token (TenantUserProvider), by email (TenantUserProvider, SignInService) and by '
        .'id (the email link); the writes that follow go by that user\'s own id, PK-01. PK-10-P3-04 also reads the '
        .'platform owner\'s email (is_platform_owner = true, the email column only) as the renewal request\'s address '
        .'when config/platform.php has none (RenewalRequests, decision 108). PK-10-P3-05: platform:owner (console only) reads '
        .'the platform owner and checks an email across companies, then writes by that row\'s id (CreatePlatformOwner)',
        "User::forPlatform() drops only the 'tenant' scope: the platform owner's queries (CompanyList, CompanyDetail) read "
        .'each company\'s owner (name, email, phone, verified, last sign-in), its active-user count and latest sign-in, and '
        .'the platform owner\'s own name on a platform event, on routes that never set a company context; they write nothing, PK-10-P3-06. PK-10-P3-08: PlanService counts the active '
        .'users of each company whose current row is on a changed plan (over_limit_count, S5-07), counts only',
    ]],
    'app/Modules/Core/Models/Branch.php' => ['withoutGlobalScope' => [
        "Branch::forPlatform() drops only the 'tenant' scope: CompanyDetail counts one company's active branches (S5-06 "
        .'usage), by its tenant_id, on a platform route; nothing else is read or written through it, PK-10-P3-06. PK-10-P3-08: '
        .'PlanService counts the active branches of each company whose current row is on a changed plan (over_limit_count, S5-07), counts only',
    ]],
    'app/Modules/Core/Services/SessionTerminator.php' => ['DB::table(' => [
        'sessions has no tenant_id and no model: its rows are deleted by the user_id of a user already read in '
        .'its company (UserService) or of the signed-in user (the /me routes), PK-02-P3-02',
    ]],
    'app/Modules/Core/Services/PasswordResetService.php' => ['DB::table(' => [
        'password_reset_tokens has no tenant_id and no model (Laravel\'s shape): its one row of the email is read '
        .'so every reset checks exactly one hash, whether or not the email has an account (no timing leak); '
        .'Laravel\'s token repository writes and deletes it, PK-02-P3-03',
    ]],
    'app/Modules/Core/Models/AuditLog.php' => ['DB::table(' => [
        'AuditLog::writeWithoutCompany() inserts one audit_logs row with tenant_id NULL (a platform event, the '
        .'platform owner\'s own event, a failed sign-in of an unknown email), which the company scope cannot '
        .'write; it refuses a tenant_id, writes only the fillable columns and reads nothing, PK-03-P2-02',
    ], 'withoutGlobalScope' => [
        "AuditLog::forPlatform() drops only the 'tenant' scope and keeps tenant_id IS NULL: CompanyDetail reads the platform "
        .'events about one company and its subscriptions (S5-06), never a company\'s own rows; append-only like every read, PK-10-P3-06',
    ]],
    'app/Modules/Accounting/Console/BooksCheck.php' => ['DB::select(' => [
        'books:check (console only, no route) runs the read-only invariant queries of rules section 5 from '
        .'app/Modules/Accounting/Invariants over every company, or the one of --tenant (bound, never interpolated), '
        .'and prints the ids it finds; a query joins on tenant_id and never writes; the one call reads each file in turn, PK-05-P3-12',
    ]],
    'app/Modules/Platform/Console/CreatePlatformOwner.php' => ['DB::table(' => [
        'platform:owner inserts the one platform owner (tenant_id NULL, is_platform_owner = 1), a users row without a '
        .'company, which BelongsToTenant refuses to save; only when no platform owner exists, from the console (no '
        .'route), with the password hashed and typed at the prompt; the later changes go by that row\'s id, PK-10-P3-05',
    ]],
    'app/Modules/Platform/Models/Subscription.php' => ['withoutGlobalScope' => [
        "Subscription::forPlatform() drops only the 'tenant' scope: the platform owner's services, job and queries "
        .'(PK-10 section 1) read every company\'s subscription rows on routes that never set a company context '
        .'(conventions C3); no company route calls it, PK-10-P2-01',
    ]],
];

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
*/

return [
    'app/Modules/Core/Models/User.php' => ['withoutGlobalScope' => [
        "User::forSignIn() drops only the 'tenant' scope: the user is read before the company is known "
        .'(TenantUserProvider, SignInService by email, the email link by id); every caller then works by '
        .'that user\'s own id, PK-01',
    ]],
];

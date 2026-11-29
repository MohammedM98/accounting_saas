<?php

/*
| The only exceptions to the scans of tests/Arch (docs/tests.md section 5). Empty in PK-00;
| PK-01 reviews it and every line added later needs the owner's review in its pull request.
|
| Shape: 'path from backend/' => ['what the scan prints' => ['why it is safe', ...]]. Each reason
| excuses one finding of that kind in that file; one more finding fails the test again. Example:
| 'app/Modules/Platform/Models/Subscription.php' => ['withoutGlobalScopes' => ['forPlatform(), PK-10']].
*/

return [];

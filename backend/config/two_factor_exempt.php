<?php

/*
| SB-07, owner's decision 6: the routes a user without confirmed two-factor may still call while the
| company requires it (EnsureTwoFactor), named one by one as route:list prints them, never by a
| pattern: sign-out, the shell's own data, and the two steps of turning two-factor on (S1-07).
*/

return [
    'POST /api/v1/logout',
    'GET /api/v1/me',
    'POST /api/v1/me/two-factor',
    'POST /api/v1/me/two-factor/confirm',
];

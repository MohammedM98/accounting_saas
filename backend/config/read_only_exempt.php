<?php

/*
| V-33, owner's decision 3: the writes a read-only company may still make (EnsureCompanyWritable),
| named one by one as route:list prints them, never by a pattern: the subscription's renewal request
| (PK-10-P3-04), sign-out, the e-mail verification resend (lookahead Q-10-08), and the user's own
| password, two-factor and sessions. PK-11 adds its data-export routes. The profile (PUT /api/v1/me)
| is not here: it stays refused.
*/

return [
    'POST /api/v1/subscription/renewal-request',
    'POST /api/v1/logout',
    'POST /api/v1/email/verification-notification',
    'PUT /api/v1/me/password',
    'POST /api/v1/me/two-factor',
    'POST /api/v1/me/two-factor/confirm',
    'POST /api/v1/me/two-factor/recovery-codes',
    'DELETE /api/v1/me/two-factor',
    'DELETE /api/v1/me/sessions',
    'DELETE /api/v1/me/sessions/{id}',
];

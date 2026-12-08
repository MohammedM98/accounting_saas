<?php

/*
| Support\Export\Exporter (docs/packages/PK-04.md section 1, decision 80): the PDFs are printed by
| headless Chromium, called directly. Its binary is CHROMIUM_PATH; it runs inside its sandbox unless
| CHROMIUM_NO_SANDBOX is set, which only a container that cannot give the sandbox what it needs sets
| (decision 84). A print that takes longer than timeout seconds is stopped, well before the web
| server's own 60 seconds give up on the request.
*/

return [
    'chromium' => env('CHROMIUM_PATH', '/usr/bin/chromium'),
    'no_sandbox' => (bool) env('CHROMIUM_NO_SANDBOX', false),
    'timeout' => 30,
];

<?php

/*
| SB-06: the browser may call the API, with its cookies, from the frontend's origin only:
| FRONTEND_URL, or APP_URL when the frontend is served from the API's own host (the stack). Laravel's
| default would answer every origin.
*/

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    'allowed_origins' => [rtrim((string) (env('FRONTEND_URL') ?: env('APP_URL', 'http://localhost')), '/')],
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => true,
];

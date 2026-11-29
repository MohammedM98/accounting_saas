<?php

namespace App\Support\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The five security headers of SB-10 on every response, errors included. The policy allows only
 * the app's own origin; no font host until PK-00-P4-04 chooses one. HSTS is sent always; the web
 * server repeats it in PK-12.
 */
class SecurityHeaders
{
    private const HEADERS = [
        'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self'; "
            ."font-src 'self'; img-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; "
            ."frame-ancestors 'none'",
        'Strict-Transport-Security' => 'max-age=31536000; includeSubDomains',
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        'Referrer-Policy' => 'same-origin',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);
        $response->headers->add(self::HEADERS);

        return $response;
    }
}

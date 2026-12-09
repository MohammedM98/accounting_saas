<?php

namespace App\Support\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The five security headers of SB-10 on every response, errors included. The policy allows only
 * the app's own origin, except <style> elements: the UI libraries write their own (Radix Select and
 * ScrollArea, the scroll lock of every modal, react-aria), so style-src-elem allows them inline;
 * style attributes and scripts stay 'self' only (PK-00-P5-01). Images also allow data:, for the QR code
 * of the two-factor setup (S1-07). The web servers send the same five
 * (deploy/compose/nginx.conf, deploy/staging/nginx.conf). HSTS is sent always.
 */
class SecurityHeaders
{
    private const HEADERS = [
        'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self'; "
            ."style-src-elem 'self' 'unsafe-inline'; font-src 'self'; img-src 'self' data:; object-src 'none'; "
            ."base-uri 'self'; form-action 'self'; frame-ancestors 'none'",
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

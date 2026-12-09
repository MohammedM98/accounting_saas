<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\call;

/*
| SB-10: every response carries the five security headers, a success and an error alike. The policy
| allows only the app's own origin (the fonts are the app's own files, PK-00-P4-04). The one
| exception is <style> elements written by the UI libraries (Radix Select and ScrollArea, the scroll
| lock of every modal, react-aria): style-src-elem allows them inline; style attributes in markup
| and every script stay 'self' only (PK-00-P5-01, frontend/e2e/csp.spec.ts). Images also allow data:,
| the two-factor QR code of S1-07 (finding 1 of docs/review/audit-pk00-pk04/report.md).
*/

const POLICY = "default-src 'self'; script-src 'self'; style-src 'self'; style-src-elem 'self' 'unsafe-inline'; "
    ."font-src 'self'; img-src 'self' data:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'";

const HEADERS = [
    'Content-Security-Policy' => POLICY,
    'Strict-Transport-Security' => 'max-age=31536000; includeSubDomains',
    'X-Content-Type-Options' => 'nosniff',
    'X-Frame-Options' => 'DENY',
    'Referrer-Policy' => 'same-origin',
];

it('SB-10 sets every security header', function (string $method, string $uri, array $server, int $status) {
    Route::get('api/v1/test/boom', fn () => throw new RuntimeException('boom'));
    $down = $status === 503;
    if ($down) {
        app()->maintenanceMode()->activate([]); // refused by a framework middleware, before any route
    }
    try {
        $response = call($method, $uri, server: $server);
    } finally {
        if ($down) {
            app()->maintenanceMode()->deactivate();
        }
    }

    $response
        ->assertStatus($status)
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'same-origin')
        ->assertHeader('Content-Security-Policy', POLICY); // the app's own origin and nothing else
})->with([
    'the health check' => ['GET', '/up', [], 200],
    'an unknown API route' => ['GET', '/api/v1/no-such-route', ['HTTP_ACCEPT' => 'application/json'], 404],
    'an unknown page' => ['GET', '/no-such-page', [], 404],
    'an unexpected error' => ['GET', '/api/v1/test/boom', ['HTTP_ACCEPT' => 'application/json'], 500],
    'maintenance mode' => ['GET', '/api/v1/no-such-route', ['HTTP_ACCEPT' => 'application/json'], 503],
]);

it('SB-10 both web servers send the same five headers on every answer', function (string $file) {
    $conf = (string) file_get_contents(base_path("../{$file}"));
    preg_match_all('/^\s*add_header\s+(\S+)\s+"([^"]*)"\s+always;/m', $conf, $sent, PREG_SET_ORDER);

    expect($sent)->toHaveCount(5) // each once: a second policy line would add a second policy
        ->and(array_column($sent, 2, 1))->toBe(HEADERS);
})->with(['deploy/compose/nginx.conf', 'deploy/staging/nginx.conf']);

/*
| The frontend half: nginx serves the built index.html, so the web server must send the same five
| headers, once each. Group `stack`: phpunit.xml leaves it out of the ordinary run, which has no web
| server to ask; `./scripts/stack.sh smoke` runs it against the stack, and the staging workflow
| against the staging address, through FRONTEND_URL.
*/
it('SB-10 the frontend index.html carries the headers', function (string $path) {
    $base = rtrim((string) getenv('FRONTEND_URL'), '/');
    expect($base)->not->toBe('', 'FRONTEND_URL names the web server to check');

    $response = Http::withoutRedirecting()->timeout(10)->get($base.$path);

    expect($response->status())->toBe(200)
        ->and($response->body())->toContain('<div id="root"></div>') // the app's page, not an error page
        ->and($response->headers())->toMatchArray([
            'Strict-Transport-Security' => ['max-age=31536000; includeSubDomains'],
            'X-Content-Type-Options' => ['nosniff'],
            'X-Frame-Options' => ['DENY'],
            'Referrer-Policy' => ['same-origin'],
            'Content-Security-Policy' => [POLICY],
        ]);
})->with([
    'the first page' => '/',
    'a deep link the app routes itself' => '/journal-entries/1',
])->group('stack');

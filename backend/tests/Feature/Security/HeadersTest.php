<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\call;

/*
| SB-10: every response carries the five security headers, a success and an error alike. The policy
| allows only the app's own origin; no font host is allowed until PK-00-P4-04 chooses one.
*/

const POLICY = "default-src 'self'; script-src 'self'; style-src 'self'; font-src 'self'; img-src 'self'; "
    ."object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'";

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

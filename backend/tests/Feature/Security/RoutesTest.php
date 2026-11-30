<?php

use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Route;

/*
| SB-01, the part PK-00 can hold before sign-in exists: every route is on the public list of
| docs/rules.md SB-01 or inside the `auth:sanctum` group. A framework or package route that
| registers itself (Laravel's storage routes, for one) fails here. PK-01's AuthenticationTest then
| calls each route without a session.
*/

/** @return list<string> "METHOD /path" of the public list in the SB-01 statement of docs/rules.md */
function sb01PublicList(): array
{
    $rules = (string) file_get_contents(base_path('../docs/rules.md'));
    preg_match('/^### SB-01 .*?\nStatement: (.*?)$/ms', $rules, $statement);
    preg_match_all('/`((?:GET|POST|PUT|PATCH|DELETE) \/[^`]*)`/', $statement[1] ?? '', $routes);

    return $routes[1];
}

/** @return list<string> "METHOD /path" of every route neither on the public list nor behind sign-in */
function routesOutsideSignIn(): array
{
    $open = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (in_array('auth:sanctum', $route->gatherMiddleware(), true)) {
            continue;
        }
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $name = $method.' /'.ltrim($route->uri(), '/');
            if (! in_array($name, sb01PublicList(), true)) {
                $open[] = $name;
            }
        }
    }
    sort($open);

    return $open;
}

it('SB-01 reads the eight routes of the public list', function () {
    expect(sb01PublicList())->toBe([
        'GET /sanctum/csrf-cookie', 'POST /api/v1/register', 'POST /api/v1/login', 'POST /api/v1/two-factor-challenge',
        'POST /api/v1/forgot-password', 'POST /api/v1/reset-password', 'GET /api/v1/email/verify/{id}/{hash}', 'GET /up',
    ]);
});

it('SB-01 no route is outside the public list or the sign-in group', function () {
    expect(routesOutsideSignIn())->toBe([]);
});

it('SB-01 finds a route outside them', function () {
    Route::get('api/v1/test/open', fn () => new JsonResource([]));
    Route::middleware('auth:sanctum')->post('api/v1/test/closed', fn () => new JsonResource([]));

    expect(routesOutsideSignIn())->toContain('GET /api/v1/test/open')
        ->and(routesOutsideSignIn())->not->toContain('POST /api/v1/test/closed');
});

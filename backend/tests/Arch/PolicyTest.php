<?php

use App\Support\PublicRoutes;
use Illuminate\Support\Facades\Route;
use Tests\Arch\Scan;
use Tests\TestCase;

/*
| SB-02 (docs/rules.md): every endpoint is authorized by an ability. No policy in the Policies
| folder of a module names a role (role, role_id, a comparison with key, or a role key in a
| string): a policy asks User::hasAbility through the base Policy. Every controller method a route
| calls starts with $this->authorize(, except the public list of SB-01 and the signed-in user's own
| routes below.
*/

uses(TestCase::class); // the route list needs the application

/** The signed-in user's own routes ("METHOD /uri", fnmatch): they need a session, not an ability. */
const OWN_ROUTES = [
    'POST /api/v1/logout',
    '* /api/v1/me',
    '* /api/v1/me/*',
    'POST /api/v1/email/verification-notification',
];

it('SB-02 no policy names a role (fails on its fixture)', function () {
    $file = 'tests/Arch/fixtures/policy/Modules/Trade/Policies/InvoicePolicy.php';

    expect(Scan::policies(Scan::fixture('policy/Modules')))->toBe([
        "{$file}:12  'owner'",
        "{$file}:12  key ===",
        "{$file}:12  role",
        "{$file}:17  role_id",
        "{$file}:22  'data_entry'",
        "{$file}:22  'viewer'",
        "{$file}:22  key !==",
    ]);
});

it('SB-02 no policy names a role on app/', function () {
    expect(Scan::policies(Scan::backend().'/app/Modules'))->toBe([]);
});

it('SB-02 a controller method that does not authorize first fails (its fixture)', function () {
    $file = 'tests/Arch/fixtures/policy/Modules/Trade/Http/Controllers/InvoiceController.php';

    expect(Scan::notAuthorizingFirst(Scan::actionsIn(Scan::fixture('policy/Modules/Trade/Http/Controllers'))))->toBe([
        "{$file}:17  store",
        "{$file}:25  show",
    ]);
});

it('SB-02 every routed controller method authorizes first, but the public list and the user\'s own routes', function () {
    $actions = $exempt = $unchecked = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $controller = $route->getControllerClass();
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $name = "{$method} /".ltrim($route->uri(), '/');
            $open = in_array($name, PublicRoutes::LIST, true)
                || array_filter(OWN_ROUTES, fn (string $own) => fnmatch($own, $name)) !== [];
            if ($open) {
                $exempt[] = $name;
            } elseif ($controller === null || ! str_starts_with($controller, 'App\\Modules\\')) {
                $unchecked[] = $name; // a closure or a controller outside the modules cannot be checked
            } else {
                $actions[] = new ReflectionMethod($controller, $route->getActionMethod());
            }
        }
    }

    expect($unchecked)->toBe([])
        ->and(Scan::notAuthorizingFirst($actions))->toBe([])
        ->and($actions)->not->toBe([]) // GET /api/v1/roles at least
        ->and($exempt)->toContain('GET /api/v1/me', 'PUT /api/v1/me', 'POST /api/v1/logout');
});

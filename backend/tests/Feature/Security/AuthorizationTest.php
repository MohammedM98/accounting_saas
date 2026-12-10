<?php

namespace Tests\Feature\Security\Authorization;

use App\Modules\Core\Abilities;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Modules\Platform\Models\Plan;
use App\Support\TenantContext;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\Support\AbilityMap;
use Tests\Support\ApiRoutes;
use Tests\Support\Subscriptions;
use Tests\Support\TwoCompanies;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\json;
use function Pest\Laravel\withoutMiddleware;

/*
| SB-02: every endpoint is authorized by an ability (docs/rules.md; docs/tests.md section 4). A
| user of each of the four roles calls every route of route:list under /api/v1, but the public list
| of SB-01 and /api/v1/platform, as tests/Support/AbilityMap.php says. A role that holds one of the
| route's abilities in config/abilities.php (conventions C5), or any role on a "signed in" route,
| gets success; a role without one gets 403 forbidden, with an empty body, so no rule answers before
| the ability, and nothing is written. A route missing from the map fails, so every later package
| adds its routes.
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/**
 * One company with a user of each role of config/abilities.php, keyed by role (the registering owner
 * for owner), and a viewer that the user routes act on.
 *
 * @return array{0: array<string, User>, 1: User}
 */
function oneCompany(): array
{
    $owner = app(RegistrationService::class)->register(['name' => 'شركة النور للتجارة', 'legal_name' => 'شركة النور للتجارة م.خ.م',
        'tax_number' => '562345678', 'base_currency_code' => 'ILS'],
        ['name' => 'سامي خليل', 'email' => 'owner@nour.test', 'phone' => '0599123456', 'password' => TwoCompanies::PASSWORD]);
    Auth::forgetGuards(); // registration signs its owner in
    // The walk adds users and switches branches on as the owner: a plan with no limit, so V-32 never answers first.
    Subscriptions::onPlan($owner, Plan::factory()->create(['max_users' => null, 'max_branches' => null]));
    $member = fn (string $role, string $email) => app(TenantContext::class)->run((int) $owner->tenant_id,
        fn () => User::factory()->role($role)->create(['email' => $email, 'password' => Hash::make(TwoCompanies::PASSWORD)]));

    $roles = [];
    foreach (Abilities::roles() as $role) {
        $roles[$role] = $role === 'owner' ? $owner : $member($role, "{$role}@nour.test");
    }

    return [$roles, $member('viewer', 'target@nour.test')];
}

/**
 * Walks every route of the test with each of the four roles as $map says, and lists what went wrong:
 * a route with no line, a line with no route, no ability or no ability on a route not of the user's own account of C5, and each answer that is not the
 * one C5 gives the role.
 *
 * @param  array<string, Closure(User, User): array<string, mixed>>  $map
 * @return list<string>
 */
function authorizationFailures(array $map): array
{
    // Four users call every route: the limiters would answer 429 before the walk ends.
    withoutMiddleware(ThrottleRequests::class);
    [$roles, $target] = oneCompany();
    $failures = [];
    foreach (ApiRoutes::walked() as $name => [$method, $route]) {
        if (! isset($map[$name])) {
            $failures[] = "{$name} is missing from tests/Support/AbilityMap.php";

            continue;
        }
        foreach ($roles as $role => $caller) {
            $failure = callAs($name, $role, $caller, $method, $route, $map[$name]($caller, $target));
            if ($failure !== null) {
                $failures[] = "{$name} {$failure}";
            }
        }
    }
    foreach (array_diff(array_keys($map), array_keys(ApiRoutes::walked())) as $line) {
        $failures[] = "{$line} is in tests/Support/AbilityMap.php but is no route of the test";
    }

    return array_values(array_unique($failures));
}

/**
 * Calls $route as $caller, and answers what went wrong, or null.
 *
 * @param  array<string, mixed>  $case
 */
function callAs(string $name, string $role, User $caller, string $method, RouteDefinition $route, array $case): ?string
{
    if ($unknown = array_diff($case['abilities'], Abilities::all())) {
        return 'names '.implode(', ', $unknown).', which is no ability of config/abilities.php';
    }
    if ($case['abilities'] === AbilityMap::SIGNED_IN && ! AbilityMap::isOwn($name)) {
        return 'needs no ability but is no route of the user\'s own account (AbilityMap::OWN_ROUTES)';
    }
    $allowed = $case['abilities'] === AbilityMap::SIGNED_IN || array_intersect($case['abilities'], Abilities::forRole($role)) !== [];
    if ($missing = array_diff($route->parameterNames(), array_keys($case['path']))) {
        return 'has no value for {'.implode('}, {', $missing).'}';
    }
    $path = '/'.preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => (string) $case['path'][$m[1]], $route->uri());

    Auth::forgetGuards();
    actingAs($caller, 'web');
    // A role without the ability sends nothing: the refusal comes before any rule reads the body.
    $before = $allowed ? [] : everyRow();
    $response = json($method, $path, $allowed ? $case['body'] : []);
    $status = $response->getStatusCode();

    if (! $allowed) {
        $problems = array_filter([
            $status === 403 && $response->json('code') === 'forbidden' ? null : "answered {$status} to {$role}, not 403 forbidden",
            everyRow() === $before ? null : "wrote to the database for {$role}, which it refused",
        ]);

        return $problems === [] ? null : implode('; ', $problems);
    }

    return $response->isSuccessful() && ($case['sees'] ?? fn () => true)($response, $role) ? null : "answered {$status} to {$role}, not success";
}

/**
 * Every row of every table but the migrations list, each table's rows in a fixed order: a refused
 * call writes nothing (docs/tests.md section 4).
 *
 * @return array<string, list<array<string, mixed>>>
 */
function everyRow(): array
{
    static $tables = null;
    $tables ??= array_column(DB::select("select TABLE_NAME as name from information_schema.TABLES
        where TABLE_SCHEMA = database() and TABLE_NAME <> 'migrations' order by TABLE_NAME"), 'name');

    return array_combine($tables, array_map(fn (string $table) => array_values(DB::table($table)->get()
        ->map(fn ($row) => (array) $row)->sortBy(fn (array $row) => json_encode($row))->all()), $tables));
}

it('SB-02 every action is refused to a role without the ability', function () {
    expect(authorizationFailures(AbilityMap::routes()))->toBe([]);
});

it('SB-02 a route missing from the map fails', function () {
    ApiRoutes::addForTest(fn () => Route::get('test/sb02/things', fn () => new JsonResource([])));

    expect(authorizationFailures(AbilityMap::routes()))
        ->toBe(['GET /api/v1/test/sb02/things is missing from tests/Support/AbilityMap.php']);
});

it('SB-02 finds a role let through, a write before the refusal, and a wrong map line', function () {
    ApiRoutes::addForTest(function () {
        Route::get('test/sb02/guarded', function () {
            Gate::authorize('viewAny', User::class);

            return new JsonResource([]);
        });
        Route::get('test/sb02/open', fn () => new JsonResource([]));
        Route::get('test/sb02/everyone', fn () => new JsonResource([]));
        Route::post('test/sb02/writes', function () {
            User::query()->whereKey(request()->user()?->id)->update(['phone' => 'written']);
            Gate::authorize('manage', User::class);

            return new JsonResource([]);
        });
    });
    $map = AbilityMap::routes() + [
        'GET /api/v1/test/sb02/guarded' => fn () => AbilityMap::needs(['audit.view']),
        'GET /api/v1/test/sb02/open' => fn () => AbilityMap::needs(['users.manage']),
        'GET /api/v1/test/sb02/everyone' => fn () => AbilityMap::signedIn(),
        'POST /api/v1/test/sb02/writes' => fn () => AbilityMap::needs(['users.manage']),
        'GET /api/v1/test/sb02/gone' => fn () => AbilityMap::signedIn(),
    ];
    $map['GET /api/v1/roles'] = fn () => AbilityMap::needs(['roles.read']);

    expect(authorizationFailures($map))->toBe([
        'GET /api/v1/roles names roles.read, which is no ability of config/abilities.php',
        'GET /api/v1/test/sb02/open answered 200 to accountant, not 403 forbidden',
        'GET /api/v1/test/sb02/open answered 200 to data_entry, not 403 forbidden',
        'GET /api/v1/test/sb02/open answered 200 to viewer, not 403 forbidden',
        "GET /api/v1/test/sb02/everyone needs no ability but is no route of the user's own account (AbilityMap::OWN_ROUTES)",
        'POST /api/v1/test/sb02/writes wrote to the database for accountant, which it refused',
        'POST /api/v1/test/sb02/writes wrote to the database for data_entry, which it refused',
        'POST /api/v1/test/sb02/writes wrote to the database for viewer, which it refused',
        'GET /api/v1/test/sb02/gone is in tests/Support/AbilityMap.php but is no route of the test',
    ]);
});

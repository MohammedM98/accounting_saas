<?php

namespace Tests\Feature\Security\Authorization;

use App\Modules\Core\Abilities;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Support\PublicRoutes;
use App\Support\TenantContext;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\Support\AbilityMap;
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
 * One company with a user of each role, keyed by role, and a viewer that the user routes act on.
 *
 * @return array{0: array<string, User>, 1: User}
 */
function oneCompany(): array
{
    $owner = app(RegistrationService::class)->register(['name' => 'شركة النور للتجارة', 'legal_name' => 'شركة النور للتجارة م.خ.م',
        'tax_number' => '562345678', 'base_currency_code' => 'ILS'],
        ['name' => 'سامي خليل', 'email' => 'owner@nour.test', 'phone' => '0599123456', 'password' => TwoCompanies::PASSWORD]);
    Auth::forgetGuards(); // registration signs its owner in
    $member = fn (string $role, string $email) => app(TenantContext::class)->run((int) $owner->tenant_id,
        fn () => User::factory()->role($role)->create(['email' => $email, 'password' => Hash::make(TwoCompanies::PASSWORD)]));

    return [['owner' => $owner, 'accountant' => $member('accountant', 'accountant@nour.test'),
        'data_entry' => $member('data_entry', 'entry@nour.test'), 'viewer' => $member('viewer', 'viewer@nour.test')],
        $member('viewer', 'target@nour.test')];
}

/**
 * Walks every route of the test with each of the four roles as $map says, and lists what went wrong:
 * a route with no line, a line with no route or no ability of C5, and each answer that is not the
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
    $failures = $walked = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/') || preg_match('#^api/v1/platform(/|$)#', $route->uri())) {
            continue;
        }
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $name = "{$method} /{$route->uri()}";
            if (in_array($name, PublicRoutes::LIST, true)) {
                continue;
            }
            $walked[] = $name;
            if (! isset($map[$name])) {
                $failures[] = "{$name} is missing from tests/Support/AbilityMap.php";

                continue;
            }
            foreach ($roles as $role => $caller) {
                $failure = callAs($role, $caller, $method, $route->uri(), $map[$name]($caller, $target));
                if ($failure !== null) {
                    $failures[] = "{$name} {$failure}";
                }
            }
        }
    }
    foreach (array_diff(array_keys($map), $walked) as $line) {
        $failures[] = "{$line} is in tests/Support/AbilityMap.php but is no route of the test";
    }

    return array_values(array_unique($failures));
}

/**
 * Calls $uri as $caller, and answers what went wrong, or null.
 *
 * @param  array<string, mixed>  $case
 */
function callAs(string $role, User $caller, string $method, string $uri, array $case): ?string
{
    if ($unknown = array_diff($case['abilities'], Abilities::all())) {
        return 'names '.implode(', ', $unknown).', which is no ability of config/abilities.php';
    }
    $allowed = $case['abilities'] === AbilityMap::SIGNED_IN || array_intersect($case['abilities'], Abilities::forRole($role)) !== [];
    $path = '/'.preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => (string) ($case['path'][$m[1]] ?? "{{$m[1]}}"), $uri);

    Auth::forgetGuards();
    actingAs($caller, 'web');
    // A role without the ability sends nothing: the refusal comes before any rule reads the body.
    $before = $allowed ? [] : everyRow();
    $response = json($method, $path, $allowed ? $case['body'] : []);
    $status = $response->status();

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

    return array_combine($tables, array_map(fn (string $table) => DB::table($table)->get()
        ->map(fn ($row) => (array) $row)->sortBy(fn (array $row) => json_encode($row))->values()->all(), $tables));
}

/** Routes in the /api/v1 group that live only for this test, built by $routes. */
function testRoutes(Closure $routes): void
{
    Route::middleware('api')->prefix('api/v1')->group(fn () => Route::middleware(PublicRoutes::GROUP)->group($routes));
}

it('SB-02 every action is refused to a role without the ability', function () {
    expect(authorizationFailures(AbilityMap::routes()))->toBe([]);
});

it('SB-02 a route missing from the map fails', function () {
    testRoutes(fn () => Route::get('test/sb02/things', fn () => new JsonResource([])));

    expect(authorizationFailures(AbilityMap::routes()))
        ->toBe(['GET /api/v1/test/sb02/things is missing from tests/Support/AbilityMap.php']);
});

it('SB-02 finds a route that lets a role without the ability through or writes before refusing, and a line with no route or no ability', function () {
    testRoutes(function () {
        Route::get('test/sb02/guarded', function () {
            Gate::authorize('viewAny', User::class);

            return new JsonResource([]);
        });
        Route::get('test/sb02/open', fn () => new JsonResource([]));
        Route::post('test/sb02/writes', function () {
            User::query()->whereKey(request()->user()?->id)->update(['phone' => 'written']);
            Gate::authorize('manage', User::class);

            return new JsonResource([]);
        });
    });
    $map = AbilityMap::routes() + [
        'GET /api/v1/test/sb02/guarded' => fn () => AbilityMap::needs(['audit.view']),
        'GET /api/v1/test/sb02/open' => fn () => AbilityMap::needs(['users.manage']),
        'POST /api/v1/test/sb02/writes' => fn () => AbilityMap::needs(['users.manage']),
        'GET /api/v1/test/sb02/gone' => fn () => AbilityMap::signedIn(),
    ];
    $map['GET /api/v1/roles'] = fn () => AbilityMap::needs(['roles.read']);

    expect(authorizationFailures($map))->toBe([
        'GET /api/v1/roles names roles.read, which is no ability of config/abilities.php',
        'GET /api/v1/test/sb02/open answered 200 to accountant, not 403 forbidden',
        'GET /api/v1/test/sb02/open answered 200 to data_entry, not 403 forbidden',
        'GET /api/v1/test/sb02/open answered 200 to viewer, not 403 forbidden',
        'POST /api/v1/test/sb02/writes wrote to the database for accountant, which it refused',
        'POST /api/v1/test/sb02/writes wrote to the database for data_entry, which it refused',
        'POST /api/v1/test/sb02/writes wrote to the database for viewer, which it refused',
        'GET /api/v1/test/sb02/gone is in tests/Support/AbilityMap.php but is no route of the test',
    ]);
});

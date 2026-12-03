<?php

namespace Tests\Feature\Security\Authentication;

use App\Modules\Core\Enums\TenantStatus;
use App\Modules\Core\Http\Middleware\EnsureCompanyActive;
use App\Modules\Core\Http\Middleware\SetTenantContext;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Support\PublicRoutes;
use App\Support\TenantContext;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\TestRoutes;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\call;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

/*
| SB-01: every route answers a guest 401 unauthenticated, whatever it asks for, except the public
| list of docs/rules.md, kept in App\Support\PublicRoutes; a user of a suspended company gets 403
| company_blocked on every route and loses the session. SB-03: the /api/v1 group runs inside the
| signed-in user's company, so a company model of another company in the path answers 404.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => TestRoutes::company());
afterEach(fn () => app(TenantContext::class)->clear());

/** Runs $fn as $tenant. */
function asCompany(Tenant $tenant, callable $fn): mixed
{
    return app(TenantContext::class)->run($tenant->id, $fn);
}

/** A user of $tenant. */
function userOf(Tenant $tenant): User
{
    return asCompany($tenant, fn () => User::factory()->create());
}

/** The platform owner: no company, so the row is written straight to the table (the model refuses it). */
function platformOwner(): User
{
    $id = DB::table('users')->insertGetId(['tenant_id' => null, 'is_platform_owner' => true, 'name' => 'Owner',
        'email' => 'owner@platform.test', 'password' => bcrypt('password')]);

    return User::forSignIn()->findOrFail($id);
}

/** @return list<string> "METHOD /path" of the public list in the SB-01 statement of docs/rules.md */
function publicListOfTheRules(): array
{
    preg_match('/^### SB-01 .*?\nStatement: (.*?)$/ms', (string) file_get_contents(base_path('../docs/rules.md')), $statement);
    preg_match_all('/`((?:GET|POST|PUT|PATCH|DELETE) \/[^`]*)`/', $statement[1] ?? '', $routes);

    return $routes[1];
}

/**
 * Calls every route but the public list as a guest, asking for JSON and for a page, and lists each
 * one that does not answer 401 unauthenticated.
 *
 * @return list<string>
 */
function routesOpenToGuests(): array
{
    $open = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $name = $method.' /'.ltrim($route->uri(), '/');
            if (in_array($name, PublicRoutes::LIST, true)) {
                continue;
            }
            $uri = '/'.ltrim((string) preg_replace('/\{[^}]+\}/', '1', $route->uri()), '/');
            foreach (['application/json', 'text/html'] as $accept) {
                $response = call($method, $uri, server: ['HTTP_ACCEPT' => $accept]);
                if ($response->status() !== 401 || $response->json('code') !== 'unauthenticated') {
                    $open[] = "{$name} ({$accept}) {$response->status()}";
                }
            }
        }
    }

    return $open;
}

it('SB-01 the public list is the one of docs/rules.md', function () {
    expect(PublicRoutes::LIST)->toBe(publicListOfTheRules());
});

it('SB-01 every route but the public list needs sign-in', function () {
    expect(routesOpenToGuests())->toBe([]);
});

it('SB-01 finds a route added outside the group', function () {
    Route::get('api/v1/test/open', fn () => new JsonResource([]));

    expect(routesOpenToGuests())->toBe(['GET /api/v1/test/open (application/json) 200', 'GET /api/v1/test/open (text/html) 200']);
});

it('SB-01 a route of the public list inside the group needs no sign-in', function () {
    $user = userOf(Tenant::factory()->create());

    // From the frontend's origin, so Sanctum starts the session the sign-in writes to.
    postJson('/api/v1/login', ['email' => $user->email, 'password' => 'password'], ['Origin' => config('cors.allowed_origins')[0]])
        ->assertOk()->assertExactJson(['data' => ['two_factor' => false]]);
});

it('SB-01 a route of the public list runs as no company, whatever session the browser holds', function () {
    $blocked = Tenant::factory()->create();
    $stale = userOf($blocked);
    $blocked->forceFill(['status' => TenantStatus::Suspended])->save();
    $other = userOf(Tenant::factory()->create());

    // The browser still holds the session of a user whose company was suspended since.
    actingAs($stale, 'web');
    postJson('/api/v1/login', ['email' => $other->email, 'password' => 'password'], ['Origin' => config('cors.allowed_origins')[0]])->assertOk();
    expect(Auth::guard('web')->id())->toBe($other->id);
});

it('SB-01 a bearer token is no way in', function () {
    getJson('/api/v1/test/context', ['Authorization' => 'Bearer 1|abc'])->assertStatus(401)->assertJsonPath('code', 'unauthenticated');
});

it('runs a signed-in request as its company, and the platform owner as none', function () {
    $tenant = Tenant::factory()->create();

    actingAs(userOf($tenant), 'web')->getJson('/api/v1/test/context')->assertOk()->assertExactJson(['data' => ['tenant_id' => $tenant->id]]);
    Auth::forgetGuards();
    actingAs(platformOwner(), 'web')->getJson('/api/v1/test/context')->assertOk()->assertExactJson(['data' => ['tenant_id' => null]]);
});

it('SB-01 a user of a suspended company gets company_blocked', function () {
    $tenant = Tenant::factory()->create();
    $user = userOf($tenant);
    actingAs($user, 'web')->getJson('/api/v1/test/context')->assertOk();

    // Suspended while the session is open: its next call is refused and the session ends.
    $tenant->forceFill(['status' => TenantStatus::Suspended])->save();
    asCompany($tenant, fn () => $user->forceFill(['remember_token' => 'remembered'])->save());

    actingAs($user, 'web')->getJson('/api/v1/test/context')
        ->assertStatus(403)->assertExactJson(['message' => __('errors.company_blocked', [], 'ar'), 'code' => 'company_blocked']);
    expect(Auth::guard('web')->guest())->toBeTrue()
        // Sign-out cycles the remember token through TenantUserProvider, with no company set.
        ->and(User::forSignIn()->whereKey($user->id)->value('remember_token'))->not->toBe('remembered');

    actingAs($user, 'web')->postJson('/api/v1/test/echo')->assertStatus(403)->assertJsonPath('code', 'company_blocked');
});

it('SB-03 a company model of another company in the path answers 404', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $ours = asCompany($a, fn () => Branch::factory()->create());
    $theirs = asCompany($b, fn () => Branch::factory()->create());

    actingAs(userOf($a), 'web');
    getJson("/api/v1/test/branches/{$ours->id}")->assertOk()->assertExactJson(['data' => ['id' => $ours->id]]);
    getJson("/api/v1/test/branches/{$theirs->id}")->assertStatus(404)->assertJsonPath('code', 'not_found');
    getJson('/api/v1/test/branches/999999')->assertStatus(404)->assertJsonPath('code', 'not_found');
});

it('runs the group in the order of the contract', function () {
    $route = Route::getRoutes()->match(request()->create('/api/v1/test/branches/1'));
    $order = array_values(array_filter(
        array_map(fn ($m) => is_string($m) ? explode(':', $m)[0] : null, app('router')->gatherRouteMiddleware($route)),
        fn ($m) => in_array($m, [Authenticate::class, SetTenantContext::class, EnsureCompanyActive::class, ThrottleRequests::class, SubstituteBindings::class], true),
    ));

    expect($order)->toBe([Authenticate::class, SetTenantContext::class, EnsureCompanyActive::class, ThrottleRequests::class, SubstituteBindings::class]);
});

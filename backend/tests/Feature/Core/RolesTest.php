<?php

namespace Tests\Feature\Core\Roles;

use App\Modules\Core\Abilities;
use App\Modules\Core\Models\Permission;
use App\Modules\Core\Models\Role;
use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\TwoCompanies;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;

/*
| GET /api/v1/roles (S1-10 part 5, docs/packages/PK-02.md PK-02-P3-01): the company's four fixed
| roles with their abilities and the number of their active users, for roles.view or users.manage.
| The checks read the abilities of the user's role from the database, never its name (SB-02).
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/** A user of the company of $owner with the role $key, written as that company. */
function colleague(User $owner, string $key, bool $active = true): User
{
    return app(TenantContext::class)->run((int) $owner->tenant_id, function () use ($key, $active) {
        $user = User::factory()->role($key)->create();
        $user->forceFill(['is_active' => $active])->save();

        return $user;
    });
}

/** @return array<string, list<string>> each role key's abilities, as GET /api/v1/roles answers them to $user */
function abilitiesByRole(User $user): array
{
    Auth::forgetGuards();
    $rows = actingAs($user, 'web')->getJson('/api/v1/roles')->assertOk()->json('data');

    return array_column($rows, 'abilities', 'key');
}

it('Given the matrix, when it opens, then journal.post reads yes for owner and accountant and no for data entry and viewer, as in conventions C5', function () {
    $owner = TwoCompanies::make()->a;

    $held = abilitiesByRole($owner);

    expect(array_keys(array_filter($held, fn (array $abilities) => in_array('journal.post', $abilities, true))))->toBe(['owner', 'accountant'])
        // docs/packages/PK-02.md section 2: invoices.approve by owner, accountant and data entry.
        ->and(array_keys(array_filter($held, fn (array $abilities) => in_array('invoices.approve', $abilities, true))))->toBe(['owner', 'accountant', 'data_entry']);
});

it('Given an accountant, when they open /roles, then the answer is 403 forbidden (refused: only the owner holds roles.view)', function () {
    $owner = TwoCompanies::make()->a;

    foreach (['accountant', 'data_entry', 'viewer'] as $key) {
        Auth::forgetGuards();
        actingAs(colleague($owner, $key), 'web')->getJson('/api/v1/roles')->assertForbidden()->assertJsonPath('code', 'forbidden');
    }
});

it('Given the owner, when they look for a way to change a role, then the API has no write route for roles (refused)', function () {
    $writes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => preg_match('#(^|/)(roles|permissions)(/|$)#', $route->uri()) === 1)
        ->flatMap(fn ($route) => array_diff($route->methods(), ['GET', 'HEAD']))
        ->all();

    expect($writes)->toBe([]);
});

it('answers the four roles in the order of conventions C5, each with its abilities and its active users', function () {
    $owner = TwoCompanies::make()->a;
    colleague($owner, 'accountant');
    colleague($owner, 'accountant');
    colleague($owner, 'accountant', active: false);
    colleague($owner, 'viewer');
    $ids = app(TenantContext::class)->run((int) $owner->tenant_id, fn () => Role::query()->orderBy('id')->pluck('id')->all());

    actingAs($owner, 'web')->getJson('/api/v1/roles')->assertOk()->assertExactJson(['data' => [
        ['id' => $ids[0], 'key' => 'owner', 'name_ar' => 'مالك', 'is_system' => true, 'abilities' => Abilities::forRole('owner'), 'users_count' => 1],
        ['id' => $ids[1], 'key' => 'accountant', 'name_ar' => 'محاسب', 'is_system' => true, 'abilities' => Abilities::forRole('accountant'), 'users_count' => 2],
        ['id' => $ids[2], 'key' => 'data_entry', 'name_ar' => 'مدخل بيانات', 'is_system' => true, 'abilities' => Abilities::forRole('data_entry'), 'users_count' => 0],
        ['id' => $ids[3], 'key' => 'viewer', 'name_ar' => 'مشاهد', 'is_system' => true, 'abilities' => Abilities::forRole('viewer'), 'users_count' => 1],
    ]]);
});

it('answers only the company\'s own roles and counts only its own users', function () {
    $companies = TwoCompanies::make();
    colleague($companies->a, 'viewer');
    colleague($companies->a, 'viewer');

    $rows = actingAs($companies->b, 'web')->getJson('/api/v1/roles')->assertOk()->json('data');

    $ofB = app(TenantContext::class)->run((int) $companies->b->tenant_id, fn () => Role::query()->orderBy('id')->pluck('id')->all());
    expect(array_column($rows, 'id'))->toBe($ofB)
        ->and(array_column($rows, 'users_count', 'key'))->toBe(['owner' => 1, 'accountant' => 0, 'data_entry' => 0, 'viewer' => 0]);
});

it('allows users.manage without roles.view, and nothing once the role holds neither: the check reads abilities, not the role name', function () {
    $owner = TwoCompanies::make()->a;
    $drop = fn (string $ability) => app(TenantContext::class)->run((int) $owner->tenant_id,
        fn () => Permission::where('role_id', $owner->role_id)->where('ability', $ability)->delete());

    $drop('roles.view');
    Auth::forgetGuards();
    actingAs($owner->fresh() ?? $owner, 'web')->getJson('/api/v1/roles')->assertOk();

    $drop('users.manage');
    Auth::forgetGuards();
    actingAs($owner->fresh() ?? $owner, 'web')->getJson('/api/v1/roles')->assertForbidden()->assertJsonPath('code', 'forbidden');
});

it('refuses the platform owner with 403 forbidden: they hold no company ability', function () {
    $id = DB::table('users')->insertGetId(['tenant_id' => null, 'is_platform_owner' => true, 'name' => 'Owner',
        'email' => 'owner@platform.test', 'password' => bcrypt('password')]);

    actingAs(User::forSignIn()->findOrFail($id), 'web')->getJson('/api/v1/roles')->assertForbidden()->assertJsonPath('code', 'forbidden');
});

it('401 without a session', function () {
    getJson('/api/v1/roles')->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
});

it('reads the role\'s permissions once per request', function () {
    $owner = TwoCompanies::make()->a;
    app(TenantContext::class)->set((int) $owner->tenant_id);

    DB::enableQueryLog();
    $checks = [$owner->hasAbility('roles.view'), $owner->hasAbility('users.manage'), $owner->hasAbility('no.such')];
    $reads = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'from `permissions`'));

    expect($checks)->toBe([true, true, false])->and($reads)->toHaveCount(1);
});

it('reads the abilities again when the role on the same instance changes', function () {
    $owner = TwoCompanies::make()->a;
    app(TenantContext::class)->set((int) $owner->tenant_id);
    expect($owner->hasAbility('journal.post'))->toBeTrue();

    $owner->role_id = (int) Role::where('key', 'viewer')->value('id');

    expect($owner->hasAbility('journal.post'))->toBeFalse()->and($owner->abilities())->toBe(Abilities::forRole('viewer'));
});

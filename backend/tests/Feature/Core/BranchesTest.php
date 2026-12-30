<?php

namespace Tests\Feature\Core\Branches;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Role;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\BranchService;
use App\Modules\Core\Services\RegistrationService;
use App\Modules\Platform\Models\Plan;
use App\Support\Exceptions\ApiException;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Locks;
use Tests\Support\Subscriptions;

use function Pest\Laravel\actingAs;

/*
| The branches of S1-11 (docs/packages/PK-03.md PK-03-P3-06): the list every user of the company reads
| (active branches only without branches.manage, decision 72), and the owner's add, edit, make-default,
| switch off and on, and delete. The default branch is kept twice, branches.is_default and the setting
| default_branch_id, moved together in one transaction (screens S1, point 15); it is never switched off
| or deleted (decision 64); a branch anything points at is not deleted (R-12).
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());
afterEach(fn () => app(TenantContext::class)->clear());

/** A company registered as S1-02 does it, with its default branch MAIN; its owner. */
function nour(string $email = 'owner@nour.test'): User
{
    $owner = app(RegistrationService::class)->register(['name' => 'شركة النور للتجارة', 'legal_name' => null,
        'tax_number' => '562345678', 'base_currency_code' => 'ILS'],
        ['name' => 'سامي خليل', 'email' => $email, 'phone' => '0599123456', 'password' => 'Nour-Trade-2026!']);
    Auth::forgetGuards(); // registration signs its owner in

    return $owner;
}

/** @param  callable(): mixed  $fn */
function inCompanyOf(User $user, callable $fn): mixed
{
    return app(TenantContext::class)->run((int) $user->tenant_id, $fn);
}

function member(User $owner, string $role): User
{
    return inCompanyOf($owner, fn () => User::factory()->role($role)->create(['email' => "{$role}.{$owner->tenant_id}@nour.test"]));
}

/** @param  array<string, mixed>  $values */
function branch(User $owner, string $code, string $name, array $values = []): Branch
{
    return inCompanyOf($owner, fn () => Branch::factory()->create(['code' => $code, 'name' => $name, ...$values]));
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function call(User $user, string $method, string $uri, array $body = []): TestResponse
{
    Auth::forgetGuards(); // Sanctum's guard keeps the last user between calls of one test

    return actingAs($user, 'web')->json($method, $uri, $body);
}

/** @return array<string, bool> the company's branches as stored, code => is_default */
function defaults(User $owner): array
{
    return DB::table('branches')->where('tenant_id', $owner->tenant_id)->orderBy('code')->pluck('is_default', 'code')
        ->map(fn ($value) => (bool) $value)->all();
}

function defaultSetting(User $owner): mixed
{
    return inCompanyOf($owner, fn () => TenantSetting::valueOf('default_branch_id'));
}

function mainOf(User $owner): Branch
{
    return inCompanyOf($owner, fn () => Branch::query()->where('code', 'MAIN')->sole());
}

function lastLogId(): int
{
    return (int) DB::table('audit_logs')->max('id');
}

/** @return array<int, array<string, mixed>> the audit rows written after row $after */
function logsAfter(int $after): array
{
    return DB::table('audit_logs')->where('id', '>', $after)->orderBy('id')->get()
        ->map(fn ($row) => ['event' => $row->event, 'auditable_type' => $row->auditable_type,
            'old_values' => json_decode($row->old_values ?? 'null', true), 'new_values' => json_decode($row->new_values ?? 'null', true)])->all();
}

/**
 * The answer of a refusal with validation_failed on $field alone.
 *
 * @param  TestResponse<Response>  $response
 */
function refusedOn(TestResponse $response, string $field): void
{
    $response->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    expect(array_keys((array) $response->json('errors')))->toBe([$field]);
}

// Section 2's branch examples.

it('Given branch "رام الله" (code RAM), when it is made the default, then only it has is_default = 1, the setting default_branch_id holds its id, and the old default can now be switched off', function () {
    $owner = nour();
    $ram = branch($owner, 'RAM', 'رام الله');
    $main = mainOf($owner);
    expect(defaultSetting($owner))->toBe($main->id);

    call($owner, 'POST', "/api/v1/branches/{$ram->id}/make-default")->assertOk()
        ->assertExactJson(['data' => ['id' => $ram->id, 'code' => 'RAM', 'name' => 'رام الله', 'address' => $ram->address,
            'phone' => $ram->phone, 'is_default' => true, 'is_active' => true]]);

    expect(defaults($owner))->toBe(['MAIN' => false, 'RAM' => true])
        ->and(defaultSetting($owner))->toBe($ram->id);
    call($owner, 'POST', "/api/v1/branches/{$main->id}/deactivate")->assertOk()
        ->assertJsonPath('data.is_active', false)->assertJsonPath('data.is_default', false);
});

it('Given the default branch, when it is switched off, or deleted while nothing points at it, then it is refused with validation_failed on is_default and the row stays (decision 64)', function () {
    $owner = nour();
    $ram = branch($owner, 'RAM', 'رام الله');
    call($owner, 'POST', "/api/v1/branches/{$ram->id}/make-default")->assertOk(); // nothing points at RAM
    $before = lastLogId();

    refusedOn(call($owner, 'POST', "/api/v1/branches/{$ram->id}/deactivate"), 'is_default');
    refusedOn(call($owner, 'DELETE', "/api/v1/branches/{$ram->id}"), 'is_default');

    expect(DB::table('branches')->where('id', $ram->id)->first(['is_active', 'is_default']))->toEqual((object) ['is_active' => 1, 'is_default' => 1])
        ->and(logsAfter($before))->toBe([]);
});

it('Given a branch a user points at, when it is deleted, then it is refused with 409 has_history and the row stays; a new branch nothing points at is deleted', function () {
    $owner = nour();
    $nablus = branch($owner, 'NBL', 'نابلس');
    inCompanyOf($owner, fn () => User::query()->whereKey($owner->id)->firstOrFail()->update(['branch_id' => $nablus->id]));

    call($owner, 'DELETE', "/api/v1/branches/{$nablus->id}")->assertStatus(409)->assertJsonPath('code', 'has_history');
    expect(DB::table('branches')->where('id', $nablus->id)->exists())->toBeTrue();

    $id = call($owner, 'POST', '/api/v1/branches', ['code' => 'JNN', 'name' => 'جنين'])->assertCreated()->json('data.id');
    $before = lastLogId();
    call($owner, 'DELETE', "/api/v1/branches/{$id}")->assertOk()->assertExactJson(['data' => ['deleted' => true]]);

    expect(DB::table('branches')->where('id', $id)->exists())->toBeFalse()
        ->and(logsAfter($before))->toHaveCount(1)
        ->and(logsAfter($before)[0])->toMatchArray(['event' => 'deleted', 'auditable_type' => 'branches', 'new_values' => null]);
});

it('Given a second branch with the code MAIN, when it is saved, then it is refused with validation_failed on code', function () {
    $owner = nour();
    $other = nour('owner@other.test'); // another company's MAIN does not count
    $ram = branch($owner, 'RAM', 'رام الله');

    refusedOn(call($owner, 'POST', '/api/v1/branches', ['code' => 'MAIN', 'name' => 'فرع ثانٍ']), 'code');
    refusedOn(call($owner, 'PUT', "/api/v1/branches/{$ram->id}", ['code' => 'MAIN', 'name' => 'رام الله']), 'code');
    expect(defaults($owner))->toBe(['MAIN' => true, 'RAM' => false]);

    // Its own code is no clash, and another company's MAIN is free.
    call($owner, 'PUT', "/api/v1/branches/{$ram->id}", ['code' => 'RAM', 'name' => 'رام الله - المصيون'])->assertOk()
        ->assertJsonPath('data.name', 'رام الله - المصيون');
    call($other, 'POST', '/api/v1/branches', ['code' => 'RAM', 'name' => 'رام الله'])->assertCreated();
});

it('every user of the company lists the branches and the platform owner gets 403', function () {
    $owner = nour();
    branch($owner, 'RAM', 'رام الله');
    branch($owner, 'OLD', 'الفرع القديم', ['is_active' => false]);
    nour('owner@other.test'); // another company's MAIN is never listed

    call($owner, 'GET', '/api/v1/branches')->assertOk()->assertJsonPath('meta', ['page' => 1, 'per_page' => 25, 'total' => 3])
        ->assertJsonPath('data.*.code', ['MAIN', 'OLD', 'RAM']);
    foreach (['accountant', 'data_entry', 'viewer'] as $role) {
        // Without branches.manage: the active branches only, whatever the filter (decision 72).
        $user = member($owner, $role);
        call($user, 'GET', '/api/v1/branches')->assertOk()->assertJsonPath('data.*.code', ['MAIN', 'RAM']);
        call($user, 'GET', '/api/v1/branches?filter[is_active]=0')->assertOk()->assertJsonPath('data', []);
    }

    $id = DB::table('users')->insertGetId(['tenant_id' => null, 'is_platform_owner' => true, 'name' => 'Owner',
        'email' => 'owner@platform.test', 'password' => Hash::make('password')]);
    call(User::forSignIn()->findOrFail($id), 'GET', '/api/v1/branches')->assertForbidden()->assertJsonPath('code', 'forbidden');
});

// S1-11 part 8.

it('Given a branch named on a posted invoice, when the owner deletes it, then it is refused with has_history and the row stays', function () {
    // Invoices come with PK-07, which adds its case to R12Test; today a user is what points at a branch.
    $owner = nour();
    $hebron = branch($owner, 'HEB', 'الخليل');
    $clerk = member($owner, 'data_entry');
    inCompanyOf($owner, fn () => $clerk->update(['branch_id' => $hebron->id]));

    call($owner, 'DELETE', "/api/v1/branches/{$hebron->id}")->assertStatus(409)
        ->assertExactJson(['message' => __('errors.has_history', [], 'ar'), 'code' => 'has_history']);
    expect(DB::table('branches')->where('id', $hebron->id)->exists())->toBeTrue();
});

it('Given a plan with max_branches = 1, when the owner adds a second branch, then it is refused with plan_limit_reached', function () {
    $owner = nour();
    Subscriptions::onPlan($owner, Plan::factory()->create(['max_branches' => 1]));

    call($owner, 'POST', '/api/v1/branches', ['code' => 'RAM', 'name' => 'رام الله'])->assertStatus(409)
        ->assertExactJson(['message' => __('errors.plan_limit_reached', [], 'ar'), 'code' => 'plan_limit_reached']);
    expect(defaults($owner))->toBe(['MAIN' => true]);
});

it('V-32 refuses a branch above the plan\'s limit', function () {
    $owner = nour();
    Subscriptions::onPlan($owner, Plan::factory()->create(['max_branches' => 2]));

    // Decision 163: the company's tenants row FOR UPDATE, then the branches.
    Locks::assertCompanyFirst(Locks::during(fn () => call($owner, 'POST', '/api/v1/branches', ['code' => 'RAM', 'name' => 'رام الله'])->assertCreated()), 'branches', 'for update');

    call($owner, 'POST', '/api/v1/branches', ['code' => 'HEB', 'name' => 'الخليل'])->assertStatus(409)
        ->assertJsonPath('code', 'plan_limit_reached');
    expect(defaults($owner))->toBe(['MAIN' => true, 'RAM' => false]);
});

it('every branch write takes the company row FOR UPDATE before the branches (decision 163)', function () {
    $owner = nour();
    $main = mainOf($owner);
    $ram = branch($owner, 'RAM', 'رام الله');
    app(TenantContext::class)->set((int) $owner->tenant_id);
    $branches = app(BranchService::class);

    foreach ([
        fn () => $branches->create(['code' => 'HEB', 'name' => 'الخليل']),
        fn () => $branches->update($ram, ['code' => 'RAM', 'name' => 'فرع رام الله']),
        fn () => $branches->makeDefault($ram),
        fn () => $branches->makeDefault($main),
        fn () => $branches->deactivate($ram),
        fn () => $branches->activate($ram),
        fn () => $branches->delete($ram),
    ] as $write) {
        Locks::assertCompanyFirst(Locks::during($write), 'branches', 'for update');
    }
});

it('activating a switched-off user or branch counts', function () {
    $owner = nour();
    Subscriptions::onPlan($owner, Plan::factory()->create(['max_users' => 2, 'max_branches' => 2]));
    $hebron = branch($owner, 'HEB', 'الخليل', ['is_active' => false]);
    $clerk = inCompanyOf($owner, fn () => User::factory()->role('viewer')->create(['email' => 'clerk@nour.test', 'is_active' => false]));

    // Switched off, neither counts: a second branch and a second user are added.
    call($owner, 'POST', '/api/v1/branches', ['code' => 'RAM', 'name' => 'رام الله'])->assertCreated();
    call($owner, 'POST', '/api/v1/users', ['name' => 'محاسب', 'email' => 'accountant@nour.test', 'phone' => null,
        'role_id' => inCompanyOf($owner, fn () => Role::where('key', 'accountant')->value('id')), 'branch_id' => mainOf($owner)->id,
        'password' => 'Long-Pass-2026!', 'password_confirmation' => 'Long-Pass-2026!'])->assertCreated();

    // Switching either on would pass the limit; the company's row is locked first (decisions 100 and 163).
    Locks::assertCompanyFirst(Locks::during(fn () => call($owner, 'POST', "/api/v1/branches/{$hebron->id}/activate")
        ->assertStatus(409)->assertJsonPath('code', 'plan_limit_reached')), 'branches', 'for update');
    Locks::assertCompanyFirst(Locks::during(fn () => call($owner, 'POST', "/api/v1/users/{$clerk->id}/activate")
        ->assertStatus(409)->assertJsonPath('code', 'plan_limit_reached')), 'users');
    expect(inCompanyOf($owner, fn () => [$hebron->refresh()->is_active, $clerk->refresh()->is_active]))->toBe([false, false]);

    // One switched off frees its place.
    call($owner, 'POST', '/api/v1/branches/'.inCompanyOf($owner, fn () => Branch::where('code', 'RAM')->value('id')).'/deactivate')->assertOk();
    call($owner, 'POST', "/api/v1/branches/{$hebron->id}/activate")->assertOk()->assertJsonPath('data.is_active', true);
});

it('a plan with no limit allows any number', function () {
    $owner = nour();
    Subscriptions::onPlan($owner, Plan::factory()->create(['max_users' => null, 'max_branches' => null]));

    foreach (range(1, 6) as $i) {
        call($owner, 'POST', '/api/v1/branches', ['code' => "B{$i}", 'name' => "فرع {$i}"])->assertCreated();
        call($owner, 'POST', '/api/v1/users', ['name' => "موظف {$i}", 'email' => "u{$i}@nour.test", 'phone' => null,
            'role_id' => inCompanyOf($owner, fn () => Role::where('key', 'viewer')->value('id')), 'branch_id' => mainOf($owner)->id,
            'password' => 'Long-Pass-2026!', 'password_confirmation' => 'Long-Pass-2026!'])->assertCreated();
    }
    expect(inCompanyOf($owner, fn () => [Branch::where('is_active', true)->count(), User::where('is_active', true)->count()]))->toBe([7, 7]);
});

it('Given the default branch, when its row menu opens, then it has no "تعطيل", and a direct POST /api/v1/branches/{id}/deactivate is refused with validation_failed on is_default', function () {
    $owner = nour();
    $main = mainOf($owner);

    call($owner, 'GET', '/api/v1/branches')->assertJsonPath('data.0.is_default', true); // the screen hides "تعطيل" by it
    refusedOn(call($owner, 'POST', "/api/v1/branches/{$main->id}/deactivate"), 'is_default');
    expect(DB::table('branches')->where('id', $main->id)->value('is_active'))->toBe(1);
});

it('Given branch B is made the default, when the list reloads, then only B has the badge "الافتراضي" and the setting default_branch_id is B', function () {
    $owner = nour();
    $b = branch($owner, 'BTH', 'بيت لحم');
    $before = lastLogId();

    call($owner, 'POST', "/api/v1/branches/{$b->id}/make-default")->assertOk();

    $rows = (array) call($owner, 'GET', '/api/v1/branches')->assertOk()->json('data');
    expect(array_column(array_filter($rows, fn (array $row) => $row['is_default']), 'id'))->toBe([$b->id])
        ->and(defaultSetting($owner))->toBe($b->id)
        // One row per change: the old default cleared, the new one set, the setting moved (R-11).
        ->and(array_map(fn (array $log) => [$log['auditable_type'], $log['old_values'], $log['new_values']], logsAfter($before)))->toBe([
            ['branches', ['is_default' => true], ['is_default' => false]],
            ['branches', ['is_default' => false], ['is_default' => true]],
            ['tenant_settings', ['value' => mainOf($owner)->id], ['value' => $b->id]],
        ]);
});

// The rest of the contract.

it('make-default changes both places or neither', function () {
    $owner = nour();
    $ram = branch($owner, 'RAM', 'رام الله');
    $main = mainOf($owner);
    $before = lastLogId();
    // The setting's write fails after the branches have moved: the whole move is rolled back.
    TenantSetting::updating(fn () => throw new RuntimeException('the setting could not be written'));

    expect(fn () => inCompanyOf($owner, fn () => app(BranchService::class)->makeDefault($ram)))
        ->toThrow(RuntimeException::class, 'the setting could not be written');

    expect(defaults($owner))->toBe(['MAIN' => true, 'RAM' => false])
        ->and(defaultSetting($owner))->toBe($main->id)
        ->and(logsAfter($before))->toBe([]);
});

it('refuses to make a switched-off branch the default, on is_active (decision 72)', function () {
    $owner = nour();
    $old = branch($owner, 'OLD', 'الفرع القديم', ['is_active' => false]);

    refusedOn(call($owner, 'POST', "/api/v1/branches/{$old->id}/make-default"), 'is_active');
    expect(defaults($owner))->toBe(['MAIN' => true, 'OLD' => false])->and(defaultSetting($owner))->toBe(mainOf($owner)->id);
});

it('a call on a branch already in the state it asks for answers the branch and writes nothing (decision 72)', function () {
    $owner = nour();
    $ram = branch($owner, 'RAM', 'رام الله');
    $old = branch($owner, 'OLD', 'الفرع القديم', ['is_active' => false]);
    $main = mainOf($owner);
    $before = lastLogId();

    call($owner, 'POST', "/api/v1/branches/{$main->id}/make-default")->assertOk()->assertJsonPath('data.is_default', true);
    call($owner, 'POST', "/api/v1/branches/{$ram->id}/activate")->assertOk()->assertJsonPath('data.is_active', true);
    call($owner, 'POST', "/api/v1/branches/{$old->id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);

    expect(logsAfter($before))->toBe([]);
});

it('adds, edits, switches off and on a branch, each with its audit row', function () {
    $owner = nour();
    $before = lastLogId();

    $id = call($owner, 'POST', '/api/v1/branches', ['code' => 'RAM', 'name' => 'رام الله', 'address' => 'شارع الإرسال', 'phone' => '022981234'])
        ->assertCreated()->assertJsonPath('data.is_default', false)->assertJsonPath('data.is_active', true)->json('data.id');
    call($owner, 'PUT', "/api/v1/branches/{$id}", ['code' => 'RAM', 'name' => 'رام الله', 'address' => '', 'phone' => '022981234'])
        ->assertOk()->assertJsonPath('data.address', null);
    call($owner, 'POST', "/api/v1/branches/{$id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
    call($owner, 'POST', "/api/v1/branches/{$id}/activate")->assertOk()->assertJsonPath('data.is_active', true);

    expect(array_map(fn (array $log) => [$log['event'], $log['old_values'], $log['new_values']], array_slice(logsAfter($before), 1)))->toBe([
        ['updated', ['address' => 'شارع الإرسال'], ['address' => null]],
        ['updated', ['is_active' => true], ['is_active' => false]],
        ['updated', ['is_active' => false], ['is_active' => true]],
    ])->and(logsAfter($before)[0]['event'])->toBe('created');
});

it('checks each field of the form (decision 72)', function () {
    $owner = nour();

    refusedOn(call($owner, 'POST', '/api/v1/branches', ['name' => 'رام الله']), 'code');
    refusedOn(call($owner, 'POST', '/api/v1/branches', ['code' => 'RAM']), 'name');
    refusedOn(call($owner, 'POST', '/api/v1/branches', ['code' => str_repeat('R', 21), 'name' => 'رام الله']), 'code');
    refusedOn(call($owner, 'POST', '/api/v1/branches', ['code' => 'RAM', 'name' => str_repeat('ر', 151)]), 'name');
    refusedOn(call($owner, 'POST', '/api/v1/branches', ['code' => 'RAM', 'name' => 'رام الله', 'address' => str_repeat('ش', 501)]), 'address');
    refusedOn(call($owner, 'POST', '/api/v1/branches', ['code' => 'RAM', 'name' => 'رام الله', 'phone' => str_repeat('0', 31)]), 'phone');
    // Only the form's fields reach the service (SB-04): is_default and is_active have their own routes.
    call($owner, 'POST', '/api/v1/branches', ['code' => 'RAM', 'name' => 'رام الله', 'address' => str_repeat('ش', 500),
        'is_default' => true, 'is_active' => false])->assertCreated()->assertJsonPath('data.is_default', false)->assertJsonPath('data.is_active', true);
    expect(defaults($owner))->toBe(['MAIN' => true, 'RAM' => false]);
});

it('sorts by code or name, filters by status and searches code and name', function () {
    $owner = nour();
    branch($owner, 'RAM', 'رام الله');
    branch($owner, 'NBL', 'نابلس', ['is_active' => false]);
    branch($owner, 'JNN', 'جنين');

    call($owner, 'GET', '/api/v1/branches?sort=-code')->assertJsonPath('data.*.code', ['RAM', 'NBL', 'MAIN', 'JNN']);
    call($owner, 'GET', '/api/v1/branches?sort=name')->assertJsonPath('data.*.code', ['MAIN', 'JNN', 'RAM', 'NBL']);
    call($owner, 'GET', '/api/v1/branches?filter[is_active]=0')->assertJsonPath('data.*.code', ['NBL']);
    call($owner, 'GET', '/api/v1/branches?filter[is_active]=1&per_page=2')->assertJsonPath('data.*.code', ['JNN', 'MAIN'])
        ->assertJsonPath('meta', ['page' => 1, 'per_page' => 2, 'total' => 3]);
    call($owner, 'GET', '/api/v1/branches?search=nb')->assertJsonPath('data.*.code', ['NBL']);
    call($owner, 'GET', '/api/v1/branches?search=رام')->assertJsonPath('data.*.code', ['RAM']);
    call($owner, 'GET', '/api/v1/branches?search=%25')->assertJsonPath('data', []); // % is a character, not a wildcard

    refusedOn(call($owner, 'GET', '/api/v1/branches?sort=address'), 'sort');
    refusedOn(call($owner, 'GET', '/api/v1/branches?filter[is_default]=1'), 'filter');
    refusedOn(call($owner, 'GET', '/api/v1/branches?per_page=101'), 'per_page');
});

it('only branches.manage writes: every other role gets 403 forbidden and nothing changes', function () {
    $owner = nour();
    $ram = branch($owner, 'RAM', 'رام الله');

    foreach (['accountant', 'data_entry', 'viewer'] as $role) {
        $user = member($owner, $role);
        call($user, 'POST', '/api/v1/branches', ['code' => 'JNN', 'name' => 'جنين'])->assertForbidden()->assertJsonPath('code', 'forbidden');
        call($user, 'PUT', "/api/v1/branches/{$ram->id}", ['code' => 'RAM', 'name' => 'رام'])->assertForbidden();
        foreach (['make-default', 'deactivate', 'activate'] as $action) {
            call($user, 'POST', "/api/v1/branches/{$ram->id}/{$action}")->assertForbidden();
        }
        call($user, 'DELETE', "/api/v1/branches/{$ram->id}")->assertForbidden();
    }

    expect(defaults($owner))->toBe(['MAIN' => true, 'RAM' => false])
        ->and(DB::table('branches')->where('id', $ram->id)->value('name'))->toBe('رام الله');
});

it('answers validation_failed on code when the unique key refuses a code the form let through (two saves at once)', function () {
    $owner = nour();
    $form = call($owner, 'POST', '/api/v1/branches', ['code' => 'MAIN', 'name' => 'فرع ثانٍ'])->json('errors.code');

    $refusal = null;
    try {
        inCompanyOf($owner, fn () => app(BranchService::class)->create(['code' => 'MAIN', 'name' => 'فرع ثانٍ']));
    } catch (ApiException $e) {
        $refusal = [$e->errorCode, $e->status, $e->errors];
    }
    expect($refusal)->toBe(['validation_failed', 422, ['code' => $form]]); // the same message as the form's
});

it('a PUT without address or phone clears them, as a POST would leave them empty', function () {
    $owner = nour();
    $ram = branch($owner, 'RAM', 'رام الله', ['address' => 'شارع الإرسال', 'phone' => '022981234']);

    call($owner, 'PUT', "/api/v1/branches/{$ram->id}", ['code' => 'RAM', 'name' => 'رام الله'])->assertOk()
        ->assertJsonPath('data.address', null)->assertJsonPath('data.phone', null);
});

it('an empty search lists every branch', function () {
    $owner = nour();
    branch($owner, 'RAM', 'رام الله');

    call($owner, 'GET', '/api/v1/branches?search=')->assertOk()->assertJsonPath('data.*.code', ['MAIN', 'RAM']);
});

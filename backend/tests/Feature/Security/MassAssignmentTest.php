<?php

namespace Tests\Feature\Security\MassAssignment;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Role;
use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Support\TwoCompanies;

use function Pest\Laravel\actingAs;

/*
| SB-04 on the user routes of PK-02 (PK-02-P5-01) and the branch routes of PK-03 (PK-03-P5-01): a field the Form Request does not list never reaches
| the row. The company, the owner flags, the active state, the verified email, the two-factor columns,
| the sign-in counter and the remember token are set by the services alone, never from input.
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/**
 * Fields no user route accepts, with values that would each be a takeover or a bypass if stored.
 *
 * @return array<string, mixed>
 */
function planted(User $other): array
{
    return [
        'id' => 999_999, 'tenant_id' => $other->tenant_id, 'is_owner' => true, 'is_platform_owner' => true,
        'is_active' => false, 'email_verified_at' => '2026-01-01 00:00:00', 'two_factor_secret' => 'PLANTEDSECRET',
        'two_factor_recovery_codes' => '["planted"]', 'two_factor_confirmed_at' => '2026-01-01 00:00:00',
        'failed_login_count' => 4, 'locked_until' => '2099-01-01 00:00:00', 'remember_token' => 'planted-token',
        'last_login_at' => '2026-01-01 00:00:00',
    ];
}

/** @return array<string, mixed> the stored columns of the user, read past every scope */
function row(int $id): array
{
    return (array) DB::table('users')->where('id', $id)->first([
        'tenant_id', 'is_owner', 'is_platform_owner', 'is_active', 'email_verified_at', 'two_factor_secret',
        'two_factor_recovery_codes', 'two_factor_confirmed_at', 'failed_login_count', 'locked_until', 'remember_token',
        'last_login_at', 'role_id', 'branch_id', 'email', 'name', 'phone',
    ]);
}

function signedAs(User $user): mixed
{
    Auth::forgetGuards();

    return actingAs($user, 'web');
}

it('SB-04 ignores tenant_id, is_owner and is_platform_owner on the user routes', function () {
    $companies = TwoCompanies::make();
    $owner = $companies->a;
    [$viewer, $accountant, $branch] = app(TenantContext::class)->run((int) $owner->tenant_id, fn () => [
        (int) Role::where('key', 'viewer')->value('id'), (int) Role::where('key', 'accountant')->value('id'),
        (int) Branch::where('is_default', true)->value('id'),
    ]);
    $form = ['name' => 'ليلى حداد', 'email' => 'layla@alamal.ps', 'phone' => '0599111222', 'role_id' => $accountant,
        'branch_id' => $branch, 'password' => 'Layla-Pass-2026', 'password_confirmation' => 'Layla-Pass-2026'];

    // POST /api/v1/users: the new user is an active, unverified member of the owner's company, nothing more.
    $id = (int) signedAs($owner)->postJson('/api/v1/users', [...$form, ...planted($companies->b)])->assertCreated()->json('data.id');
    $created = row($id);
    expect($id)->not->toBe(999_999)
        ->and($created)->toMatchArray([
            'tenant_id' => $owner->tenant_id, 'is_owner' => 0, 'is_platform_owner' => 0, 'is_active' => 1,
            'email_verified_at' => null, 'two_factor_secret' => null, 'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null, 'failed_login_count' => 0, 'locked_until' => null, 'last_login_at' => null,
        ])
        ->and($created['remember_token'])->not->toBe('planted-token');

    // PUT /api/v1/users/{id}: only the listed fields change.
    signedAs($owner)->putJson("/api/v1/users/{$id}", [...$form, 'name' => 'ليلى', 'role_id' => $viewer,
        'password' => null, 'password_confirmation' => null, ...planted($companies->b)])->assertOk();
    expect(row($id))->toBe([...$created, 'role_id' => $viewer, 'name' => 'ليلى'])->and(row(999_999))->toBe([]);

    // PUT /api/v1/me: the profile takes the name and the phone; not the email, the role, the branch or a flag.
    $before = row($owner->id);
    signedAs($owner)->putJson('/api/v1/me', ['name' => 'سامي', 'phone' => null, 'email' => 'taken@evil.test',
        'role_id' => $viewer, 'branch_id' => null, ...planted($companies->b)])->assertOk();
    expect(row($owner->id))->toBe([...$before, 'name' => 'سامي', 'phone' => null]);
});

it('SB-04 the user model fills only the fields of the user form', function () {
    expect((new User)->getFillable())->toBe(['branch_id', 'role_id', 'name', 'email', 'phone', 'password']);
});

it('SB-03 the user form takes a role and a branch of the company only, also for a user who holds a branch', function () {
    $companies = TwoCompanies::make();
    [$ofA, $ofB] = array_map(fn (User $owner) => app(TenantContext::class)->run((int) $owner->tenant_id, fn () => [
        'role_id' => (int) Role::where('key', 'viewer')->value('id'), 'branch_id' => (int) Branch::where('is_default', true)->value('id'),
    ]), [$companies->a, $companies->b]);
    // The branch rule also accepts the branch the user already holds, even switched off; that must not open another company's.
    $user = app(TenantContext::class)->run((int) $companies->b->tenant_id, fn () => User::factory()->create($ofB));
    $form = ['name' => 'خالد', 'email' => 'khaled@nour.ps', ...$ofB];

    foreach (['role_id', 'branch_id'] as $field) {
        signedAs($companies->b)->postJson('/api/v1/users', [...$form, $field => $ofA[$field], 'password' => 'Khaled-Pass-2026', 'password_confirmation' => 'Khaled-Pass-2026'])
            ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors([$field]);
        signedAs($companies->b)->putJson("/api/v1/users/{$user->id}", [...$form, $field => $ofA[$field]])
            ->assertStatus(422)->assertJsonValidationErrors([$field]);
    }
    signedAs($companies->b)->putJson("/api/v1/users/{$user->id}", $form)->assertOk();
    expect(row($user->id))->toMatchArray($ofB);
});

it('SB-04 ignores tenant_id, is_default and is_active on the branch routes', function () {
    $companies = TwoCompanies::make();
    $owner = $companies->a;
    $planted = ['id' => 999_999, 'tenant_id' => $companies->b->tenant_id, 'is_default' => true, 'is_active' => false, 'default_marker' => 1];
    $columns = fn (int $id): array => (array) DB::table('branches')->where('id', $id)
        ->first(['tenant_id', 'code', 'name', 'is_default', 'is_active', 'default_marker']);

    // POST: an active branch of the owner's company that is not the default; the default stays where it was.
    $id = (int) signedAs($owner)->postJson('/api/v1/branches', ['code' => 'RAM', 'name' => 'رام الله', ...$planted])->assertCreated()->json('data.id');
    $created = $columns($id);
    expect($id)->not->toBe(999_999)
        ->and($created)->toBe(['tenant_id' => $owner->tenant_id, 'code' => 'RAM', 'name' => 'رام الله', 'is_default' => 0, 'is_active' => 1, 'default_marker' => null])
        ->and(DB::table('branches')->where('tenant_id', $owner->tenant_id)->where('is_default', true)->value('code'))->toBe('MAIN');

    // PUT: only the listed fields change; B's branches are untouched.
    $before = DB::table('branches')->where('tenant_id', $companies->b->tenant_id)->get()->all();
    signedAs($owner)->putJson("/api/v1/branches/{$id}", ['code' => 'RAM', 'name' => 'رام الله التحتا', ...$planted])->assertOk();
    expect($columns($id))->toBe([...$created, 'name' => 'رام الله التحتا'])
        ->and(DB::table('branches')->where('tenant_id', $companies->b->tenant_id)->get()->all())->toEqual($before);
});

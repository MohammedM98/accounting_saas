<?php

namespace Tests\Unit\Core\UserModel;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Role;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Support\MissingTenant;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/*
| The users table of database section 3: company-owned (BelongsToTenant) except the platform owner,
| who has no company (the PK-01 check); email unique across the platform and stored lower-case;
| User::forSignIn() is the one lookup without the company scope (R-08 allow-list).
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/** Runs $fn as $tenant. */
function asCompany(Tenant $tenant, callable $fn): mixed
{
    return app(TenantContext::class)->run($tenant->id, $fn);
}

/** A users row written straight to the table, as only the database check stands in its way; a company user gets a role. */
function insertUser(?int $tenantId, bool $platformOwner, ?int $branchId = null): void
{
    $roleId = $tenantId === null ? null : app(TenantContext::class)->run($tenantId, fn () => Role::where('key', 'viewer')->value('id') ?? Role::factory()->create()->id);
    DB::table('users')->insert(['tenant_id' => $tenantId, 'branch_id' => $branchId, 'role_id' => $roleId, 'is_platform_owner' => $platformOwner,
        'name' => 'x', 'email' => fake()->unique()->safeEmail(), 'password' => 'x']);
}

it('R-08 is scoped to the company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    asCompany($a, fn () => User::factory()->create(['email' => 'sami@alamal.ps']));
    $theirs = asCompany($b, fn () => User::factory()->create(['email' => 'rami@noor.ps']));

    asCompany($a, function () use ($a, $theirs) {
        expect(User::pluck('email')->all())->toBe(['sami@alamal.ps'])
            ->and(User::find($theirs->id))->toBeNull()
            ->and(User::where('email', 'rami@noor.ps')->exists())->toBeFalse()
            ->and(User::create(['name' => 'Lina', 'email' => 'lina@alamal.ps', 'password' => 'secret-pass-1', 'role_id' => Role::where('key', 'viewer')->value('id')])->tenant_id)
            ->toBe($a->id);
    });

    expect(fn () => User::count())->toThrow(MissingTenant::class)
        // The one bypass: sign-in reads a user before the company is known.
        ->and(User::forSignIn()->where('email', 'rami@noor.ps')->value('tenant_id'))->toBe($b->id)
        ->and(User::forSignIn()->count())->toBe(3);
});

it('the platform owner has no company and a company user must have one', function () {
    $tenant = Tenant::factory()->create();

    insertUser(null, true);
    insertUser($tenant->id, false);

    $branch = asCompany($tenant, fn () => Branch::factory()->create());
    insertUser($tenant->id, false, $branch->id);

    expect(fn () => insertUser(null, false))->toThrow(QueryException::class, 'Check constraint')
        ->and(fn () => insertUser($tenant->id, true))->toThrow(QueryException::class, 'Check constraint')
        // The composite key to branches is not checked while tenant_id is NULL; the check is.
        ->and(fn () => insertUser(null, true, $branch->id))->toThrow(QueryException::class, 'Check constraint')
        ->and(User::forSignIn()->where('is_platform_owner', true)->sole()->tenant_id)->toBeNull()
        ->and(DB::table('users')->count())->toBe(3);
});

it('stores the email lower-case and unique across companies', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();

    asCompany($a, fn () => User::factory()->create(['email' => 'Owner@AlAmal.PS']));

    expect(DB::table('users')->value('email'))->toBe('owner@alamal.ps')
        ->and(fn () => asCompany($b, fn () => User::factory()->create(['email' => 'OWNER@alamal.ps'])))
        ->toThrow(UniqueConstraintViolationException::class)
        ->and(DB::table('users')->count())->toBe(1);
});

it('never serialises the password or two-factor columns', function () {
    $tenant = Tenant::factory()->create();

    $user = asCompany($tenant, function () {
        $user = User::factory()->create(['password' => 'secret-pass-1']);
        $user->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_recovery_codes' => '["a1b2c3"]',
            'two_factor_confirmed_at' => now(), 'remember_token' => 'remember-me'])->save();

        return $user->refresh();
    });
    $row = DB::table('users')->sole();

    // One needle per call: not->toContain(a, b) would pass as long as one of them is missing.
    $secrets = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at'];
    $values = ['JBSWY3DPEHPK3PXP', 'a1b2c3', 'remember-me', $row->password];

    expect(array_intersect($secrets, array_keys($user->toArray())))->toBe([])
        ->and(array_filter($values, fn (string $value) => str_contains($user->toJson(), $value)))->toBe([])
        // Stored as a bcrypt hash and as ciphertext; the model reads them back.
        ->and(Hash::check('secret-pass-1', $row->password))->toBeTrue()
        ->and($row->password)->toStartWith('$2y$')
        ->and($row->two_factor_secret)->not->toContain('JBSWY3DPEHPK3PXP')
        ->and($row->two_factor_recovery_codes)->not->toContain('a1b2c3')
        ->and($user->two_factor_secret)->toBe('JBSWY3DPEHPK3PXP');
});

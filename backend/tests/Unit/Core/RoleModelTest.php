<?php

namespace Tests\Unit\Core\RoleModel;

use App\Modules\Core\Models\Permission;
use App\Modules\Core\Models\Role;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Support\MissingTenant;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/*
| The roles and permissions tables of database section 3 (PK-02): company-owned (BelongsToTenant),
| one role per key in a company, a permission never pointing at another company's role, and the
| PK-02 users check: a company user has a role, the platform owner none.
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/** Runs $fn as $tenant. */
function asCompany(Tenant $tenant, callable $fn): mixed
{
    return app(TenantContext::class)->run($tenant->id, $fn);
}

it('R-08 roles and permissions are scoped to the company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $ours = asCompany($a, fn () => Role::factory()->create(['key' => 'accountant']));
    asCompany($a, fn () => $ours->permissions()->create(['ability' => 'journal.post']));
    $theirs = asCompany($b, fn () => Role::factory()->create(['key' => 'accountant']));
    asCompany($b, fn () => Permission::factory()->create(['role_id' => $theirs->id, 'ability' => 'journal.view']));

    asCompany($a, function () use ($a, $ours, $theirs) {
        expect(Role::pluck('id')->all())->toBe([$ours->id])
            ->and(Role::find($theirs->id))->toBeNull()
            ->and(Permission::pluck('ability')->all())->toBe(['journal.post'])
            ->and(Role::factory()->create(['key' => 'viewer'])->tenant_id)->toBe($a->id)
            // is_system is 1 on the new instance, as the column's default writes it.
            ->and(Role::factory()->make(['key' => 'data_entry'])->is_system)->toBeTrue();
    });

    expect(fn () => Role::count())->toThrow(MissingTenant::class)
        ->and(fn () => Permission::count())->toThrow(MissingTenant::class)
        // The composite key: a permission of A never points at B's role, whatever the model is told.
        ->and(fn () => asCompany($a, fn () => Permission::create(['role_id' => $theirs->id, 'ability' => 'journal.post'])))
        ->toThrow(QueryException::class, 'foreign key constraint fails')
        ->and(DB::table('permissions')->count())->toBe(2);
});

it('a company cannot have two roles with one key', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $owner = asCompany($a, fn () => Role::factory()->create(['key' => 'owner']));
    asCompany($b, fn () => Role::factory()->create(['key' => 'owner']));

    expect(fn () => asCompany($a, fn () => Role::factory()->create(['key' => 'owner'])))
        ->toThrow(UniqueConstraintViolationException::class)
        // key is a reserved word in MySQL: raw SQL quotes it (database, point 8).
        ->and(DB::select('select `key`, is_system from roles where tenant_id = ?', [$a->id]))
        ->toEqual([(object) ['key' => 'owner', 'is_system' => 1]])
        ->and(fn () => asCompany($a, fn () => $owner->permissions()->createMany([['ability' => 'users.manage'], ['ability' => 'users.manage']])))
        ->toThrow(UniqueConstraintViolationException::class)
        ->and(DB::table('roles')->count())->toBe(2);
});

it('a company user must have a role and the platform owner none', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $role = asCompany($a, fn () => Role::factory()->create(['key' => 'owner']));
    $theirs = asCompany($b, fn () => Role::factory()->create(['key' => 'owner']));
    $insert = fn (?int $tenantId, bool $platformOwner, ?int $roleId) => DB::table('users')->insert(['tenant_id' => $tenantId,
        'role_id' => $roleId, 'is_platform_owner' => $platformOwner, 'name' => 'x', 'email' => fake()->unique()->safeEmail(), 'password' => 'x']);

    $insert($a->id, false, $role->id);
    $insert(null, true, null);

    expect(fn () => $insert($a->id, false, null))->toThrow(QueryException::class, 'Check constraint')
        ->and(fn () => $insert(null, true, $role->id))->toThrow(QueryException::class, 'Check constraint')
        ->and(fn () => $insert($a->id, false, $theirs->id))->toThrow(QueryException::class, 'foreign key constraint fails')
        // The factory gives a company user a role of its own company.
        ->and(asCompany($a, fn () => User::factory()->create()->role?->tenant_id))->toBe($a->id)
        ->and(asCompany($a, fn () => User::factory()->role('accountant')->create()->role?->key))->toBe('accountant')
        ->and(DB::table('users')->count())->toBe(4);
});

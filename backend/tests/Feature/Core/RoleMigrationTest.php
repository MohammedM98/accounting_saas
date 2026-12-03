<?php

namespace Tests\Feature\Core\RoleMigration;

use App\Modules\Core\Abilities;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
| PK-02's migrations on a database that already holds companies (docs/packages/PK-02.md, P2-01): the
| four roles and their permissions are seeded for every existing company from the matrix, every
| company user gets the role owner, and the users check then asks for a role. The migrations run DDL,
| which MySQL commits at once, so this file does not use RefreshDatabase: each test ends on a fresh,
| empty, fully migrated database.
*/

afterEach(fn () => Artisan::call('migrate:fresh'));

/** Migrates a fresh database with PK-00's and PK-01's migrations only (named 0001xx). */
function migrateUpToPk01(): void
{
    $paths = array_values(array_filter(glob(database_path('migrations/*.php')) ?: [], fn (string $file) => preg_match('/_0001\d\d_/', $file) === 1));
    Artisan::call('migrate:fresh', ['--path' => $paths, '--realpath' => true]);
}

/** A company with its default branch and $users users, written as PK-01 left them: no role. */
function companyWithUsers(string $name, int $users): int
{
    $tenant = DB::table('tenants')->insertGetId(['name' => $name]);
    $branch = DB::table('branches')->insertGetId(['tenant_id' => $tenant, 'code' => 'MAIN', 'name' => 'x', 'is_default' => true]);
    foreach (range(1, $users) as $i) {
        DB::table('users')->insert(['tenant_id' => $tenant, 'branch_id' => $branch, 'is_owner' => $i === 1,
            'name' => "{$name} {$i}", 'email' => "{$i}@{$name}.test", 'password' => 'x']);
    }

    return $tenant;
}

/** @return array<string, string> the CREATE TABLE of PK-02's tables */
function pk02Schema(): array
{
    return collect(['roles', 'permissions', 'users'])
        ->mapWithKeys(fn (string $table) => [$table => DB::selectOne("show create table `{$table}`")->{'Create Table'}])->all();
}

it('existing users get the role owner', function () {
    migrateUpToPk01();
    $a = companyWithUsers('alamal', 2);
    $b = companyWithUsers('noor', 1);
    DB::table('users')->insert(['tenant_id' => null, 'is_platform_owner' => true, 'name' => 'Owner', 'email' => 'p@platform.test', 'password' => 'x']);

    expect(Artisan::call('migrate'))->toBe(0);

    foreach ([$a, $b] as $tenant) {
        $roles = DB::table('roles')->where('tenant_id', $tenant)->orderBy('id')->get();
        expect($roles->pluck('key')->all())->toBe(Abilities::roles())
            ->and($roles->pluck('name_ar')->all())->toBe(array_values(__('seed.roles', [], 'ar')))
            ->and($roles->pluck('is_system')->unique()->all())->toBe([1]);
        foreach ($roles as $role) {
            expect(DB::table('permissions')->where(['tenant_id' => $tenant, 'role_id' => $role->id])->orderBy('id')->pluck('ability')->all())
                ->toBe(Abilities::forRole($role->key));
        }
        expect(DB::table('users')->where('tenant_id', $tenant)->pluck('role_id')->unique()->all())->toBe([$roles->firstWhere('key', 'owner')?->id]);
    }

    expect(DB::table('users')->whereNull('tenant_id')->value('role_id'))->toBeNull()
        ->and(DB::table('permissions')->count())->toBe(2 * (32 + 26 + 9 + 7))
        // The PK-02 check is in place once every company user has a role.
        ->and(fn () => DB::table('users')->insert(['tenant_id' => $a, 'name' => 'x', 'email' => 'new@alamal.test', 'password' => 'x']))
        ->toThrow(QueryException::class, 'Check constraint');

    // Back to before 000203 alone and up again: down() took its rows with it, so nothing is seeded twice.
    $after = count(array_filter(glob(database_path('migrations/*.php')) ?: [], fn (string $file) => basename($file) > '2026_01_01_000203'));
    Artisan::call('migrate:rollback', ['--step' => $after + 1]);
    expect(DB::table('roles')->count())->toBe(0)
        ->and(Artisan::call('migrate'))->toBe(0)
        ->and(DB::table('roles')->count())->toBe(8)
        ->and(DB::table('users')->whereNotNull('tenant_id')->whereNull('role_id')->count())->toBe(0);
});

it('rolls back to PK-01 and migrates again to the same schema', function () {
    Artisan::call('migrate:fresh');
    $schema = pk02Schema();

    // Back to PK-01: the users check of PK-01 is back, with no role_id; the PK-02 tables are gone.
    foreach (glob(database_path('migrations/*.php')) ?: [] as $file) {
        if (preg_match('/_0001\d\d_/', $file) !== 1) {
            Artisan::call('migrate:rollback', ['--step' => 1]);
        }
    }
    $users = DB::selectOne('show create table users')->{'Create Table'};
    expect(DB::getSchemaBuilder()->hasTable('roles'))->toBeFalse()
        ->and(DB::getSchemaBuilder()->hasTable('permissions'))->toBeFalse()
        ->and($users)->not->toContain('role_id')
        ->and($users)->toContain('CONSTRAINT `users_platform_owner_check` CHECK');

    Artisan::call('migrate');
    expect(pk02Schema())->toBe($schema);
});

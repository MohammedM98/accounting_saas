<?php

use App\Modules\Core\Abilities;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PK-02 adds users.role_id (database section 3). The companies that exist get the four roles and
 * their permissions from the matrix as it stands now (a later change to it brings its own
 * migration), every company user gets the role owner, and only then does the users check of PK-02,
 * which asks a company user for a role, replace PK-01's. New companies get their roles from
 * RegistrationService (CompanyRoles::seed).
 */
return new class extends Migration
{
    public function up(): void
    {
        // DDL commits at once in MySQL: a run that failed after this point finds the column there.
        if (! Schema::hasColumn('users', 'role_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unsignedBigInteger('role_id')->nullable()->after('branch_id');
                // Company-safe reference: a user never holds another company's role (database section 1).
                $table->foreign(['tenant_id', 'role_id'])->references(['tenant_id', 'id'])->on('roles')
                    ->restrictOnDelete()->restrictOnUpdate();
            });
        }

        // The rows all or none, so a failed run leaves no company half seeded.
        DB::transaction(fn () => $this->seedRoles());

        DB::statement('ALTER TABLE users DROP CHECK users_platform_owner_check');
        DB::statement('ALTER TABLE users ADD CONSTRAINT users_platform_owner_check CHECK '
            .'((is_platform_owner = 1 AND tenant_id IS NULL AND role_id IS NULL) '
            .'OR (is_platform_owner = 0 AND tenant_id IS NOT NULL AND role_id IS NOT NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE users DROP CHECK users_platform_owner_check');
        DB::statement('ALTER TABLE users ADD CONSTRAINT users_platform_owner_check CHECK '
            .'((is_platform_owner = 1 AND tenant_id IS NULL) OR (is_platform_owner = 0 AND tenant_id IS NOT NULL))');

        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'role_id']);
            // The index MySQL made for that key would otherwise stay behind on tenant_id alone.
            $table->dropIndex('users_tenant_id_role_id_foreign');
            $table->dropColumn('role_id');
        });
        // The rows up() seeded, so running up() again does not meet them on the unique keys.
        DB::table('permissions')->delete();
        DB::table('roles')->delete();
    }

    /** The four roles and their permissions for every existing company; its users get the role owner. */
    private function seedRoles(): void
    {
        $now = now();
        foreach (DB::table('tenants')->orderBy('id')->pluck('id') as $tenantId) {
            foreach (Abilities::roles() as $key) {
                $roleId = DB::table('roles')->insertGetId(['tenant_id' => $tenantId, 'key' => $key,
                    'name_ar' => __("seed.roles.{$key}", [], 'ar'), 'is_system' => true, 'created_at' => $now, 'updated_at' => $now]);
                DB::table('permissions')->insert(array_map(fn (string $ability) => ['tenant_id' => $tenantId, 'role_id' => $roleId,
                    'ability' => $ability, 'created_at' => $now, 'updated_at' => $now], Abilities::forRole($key)));
                if ($key === 'owner') {
                    DB::table('users')->where('tenant_id', $tenantId)->update(['role_id' => $roleId]);
                }
            }
        }
    }
};

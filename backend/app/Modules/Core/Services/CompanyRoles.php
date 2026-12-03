<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Abilities;
use App\Modules\Core\Models\Role;
use App\Modules\Core\Models\Tenant;
use App\Support\TenantContext;

/**
 * Writes a new company's four fixed roles and their permissions from config/abilities.php (database
 * section 7, PK-02). RegistrationService calls it inside the registration's transaction, after the
 * default branch and before the owner, because the users check refuses a company user without a role.
 */
final class CompanyRoles
{
    /** @return Role the role owner, which the registering owner is written with */
    public function seed(Tenant $tenant): Role
    {
        return app(TenantContext::class)->run($tenant->id, function (): Role {
            $roles = [];
            foreach (Abilities::roles() as $key) {
                $roles[$key] = Role::create(['key' => $key, 'name_ar' => __("seed.roles.{$key}", [], 'ar')]);
                $roles[$key]->permissions()->createMany(array_map(fn (string $ability) => ['ability' => $ability], Abilities::forRole($key)));
            }

            return $roles['owner'];
        });
    }
}

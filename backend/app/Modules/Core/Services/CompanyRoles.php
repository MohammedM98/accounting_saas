<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Abilities;
use App\Modules\Core\Models\Permission;
use App\Modules\Core\Models\Role;
use App\Modules\Core\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Writes a new company's four fixed roles and their permissions from config/abilities.php (database
 * section 7, PK-02). RegistrationService calls it inside the registration's transaction, after the
 * default branch and before the owner, because the users check refuses a company user without a role.
 * It also reads them for S1-10.
 */
final class CompanyRoles
{
    /** @return Role the role owner, which the registering owner is written with */
    public function seed(Tenant $tenant): Role
    {
        // Its own transaction (a savepoint inside registration's): all four roles or none.
        return DB::transaction(fn (): Role => app(TenantContext::class)->run($tenant->id, function (): Role {
            $roles = [];
            $now = now();
            foreach (Abilities::roles() as $key) {
                $roles[$key] = Role::create(['key' => $key, 'name_ar' => __("seed.roles.{$key}", [], 'ar')]);
                // One insert per role; TenantBuilder writes tenant_id from the current company.
                Permission::insert(array_map(fn (string $ability) => ['role_id' => $roles[$key]->id, 'ability' => $ability,
                    'created_at' => $now, 'updated_at' => $now], Abilities::forRole($key)));
            }

            return $roles['owner'];
        }));
    }

    /**
     * The current company's four roles in the order they were seeded (conventions C5), with their
     * permissions and the number of their active users (S1-10 part 2).
     *
     * @return Collection<int, Role>
     */
    public function list(): Collection
    {
        return Role::query()->with('permissions')
            ->withCount(['users' => fn (Builder $users) => $users->where('is_active', true)])
            ->orderBy('id')->get();
    }
}

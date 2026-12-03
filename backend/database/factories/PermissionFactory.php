<?php

namespace Database\Factories;

use App\Modules\Core\Models\Permission;
use App\Modules\Core\Models\Role;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An ability of a role of the current company (TenantContext set by the test).
 *
 * @extends Factory<Permission>
 */
class PermissionFactory extends Factory
{
    protected $model = Permission::class;

    public function definition(): array
    {
        return ['role_id' => Role::factory(), 'ability' => 'reports.view'];
    }
}

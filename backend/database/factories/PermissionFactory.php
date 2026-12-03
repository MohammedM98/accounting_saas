<?php

namespace Database\Factories;

use App\Modules\Core\Models\Permission;
use App\Modules\Core\Models\Role;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An ability of a role of the current company (TenantContext set by the test), by default of its
 * viewer role, made when the company has none.
 *
 * @extends Factory<Permission>
 */
class PermissionFactory extends Factory
{
    protected $model = Permission::class;

    public function definition(): array
    {
        return ['role_id' => fn () => Role::where('key', 'viewer')->value('id') ?? Role::factory()->create()->id, 'ability' => 'reports.view'];
    }
}

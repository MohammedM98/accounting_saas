<?php

namespace Database\Factories;

use App\Modules\Core\Models\Role;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A role of the current company (TenantContext set by the test), without its permissions; a whole
 * company's roles come from CompanyRoles::seed.
 *
 * @extends Factory<Role>
 */
class RoleFactory extends Factory
{
    protected $model = Role::class;

    public function definition(): array
    {
        return ['key' => 'viewer', 'name_ar' => fn (array $attributes) => __("seed.roles.{$attributes['key']}", [], 'ar')];
    }
}

<?php

namespace Database\Factories;

use App\Modules\Core\Models\AuditLog;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An audit row of the current company (TenantContext set by the test): a branch created by nobody,
 * as a console write.
 *
 * @extends Factory<AuditLog>
 */
class AuditLogFactory extends Factory
{
    protected $model = AuditLog::class;

    public function definition(): array
    {
        return [
            'event' => 'created',
            'auditable_type' => 'branches',
            'auditable_id' => fake()->numberBetween(1, 1000),
            'new_values' => ['name' => fake()->city()],
        ];
    }
}

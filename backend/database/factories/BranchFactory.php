<?php

namespace Database\Factories;

use App\Modules\Core\Models\Branch;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A branch of the current company (TenantContext set by the test), not the default one.
 *
 * @extends Factory<Branch>
 */
class BranchFactory extends Factory
{
    protected $model = Branch::class;

    public function definition(): array
    {
        return ['code' => 'B'.fake()->unique()->numerify('###'), 'name' => fake()->city()];
    }

    public function default(): static
    {
        return $this->state(['is_default' => true]);
    }
}

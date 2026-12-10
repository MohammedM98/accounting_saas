<?php

namespace Database\Factories;

use App\Modules\Accounting\Models\CostCenter;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A final cost center of the current company at the top of the tree; a child needs its parent_id.
 *
 * @extends Factory<CostCenter>
 */
class CostCenterFactory extends Factory
{
    protected $model = CostCenter::class;

    public function definition(): array
    {
        // Nine digits: clear of any short code a test types by hand.
        $code = (string) fake()->unique()->numberBetween(100000000, 999999999);

        return ['code' => $code, 'name' => 'مركز '.$code];
    }

    public function group(): static
    {
        return $this->state(['is_group' => true]);
    }
}

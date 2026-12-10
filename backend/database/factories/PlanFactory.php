<?php

namespace Database\Factories;

use App\Modules\Platform\Models\Plan;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A plan with the limits of basic and its own code; basic() and pro() are the plans of PK-10
 * section 2 (decision 96: the tests' plans, while every database has starter from its migration).
 *
 * @extends Factory<Plan>
 */
class PlanFactory extends Factory
{
    protected $model = Plan::class;

    public function definition(): array
    {
        return ['code' => 'p'.fake()->unique()->numerify('####'), 'name_ar' => 'باقة', 'price_monthly' => '20.0000',
            'price_yearly' => '200.0000', 'currency_code' => 'USD', 'max_users' => 2, 'max_branches' => 1, 'trial_days' => 14, 'is_active' => true];
    }

    /** basic: 2 users, 1 branch, 20.00 USD a month, 200.00 a year, 14 trial days. */
    public function basic(): static
    {
        return $this->state(['code' => 'basic', 'name_ar' => 'الأساسية']);
    }

    /** pro: 10 users, 5 branches, 50.00 USD a month, 500.00 a year. */
    public function pro(): static
    {
        return $this->state(['code' => 'pro', 'name_ar' => 'الاحترافية', 'max_users' => 10, 'max_branches' => 5,
            'price_monthly' => '50.0000', 'price_yearly' => '500.0000']);
    }
}

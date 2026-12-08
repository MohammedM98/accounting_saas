<?php

namespace Database\Factories;

use App\Modules\Accounting\Models\Account;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A final asset account of the current company at the top of the tree, open to any currency; a
 * child needs its parent_id and level given.
 *
 * @extends Factory<Account>
 */
class AccountFactory extends Factory
{
    protected $model = Account::class;

    public function definition(): array
    {
        // Nine digits: never a code of the seeded chart, which has at most four.
        $code = (string) fake()->unique()->numberBetween(100000000, 999999999);

        return ['code' => $code, 'name_ar' => 'حساب '.$code, 'type' => 'asset', 'normal_balance' => 'debit'];
    }

    public function group(): static
    {
        return $this->state(['is_group' => true]);
    }
}

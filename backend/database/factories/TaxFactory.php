<?php

namespace Database\Factories;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Tax;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A 16% tax of the current company on two new final accounts of its own: a liability for sales, an
 * asset for purchases.
 *
 * @extends Factory<Tax>
 */
class TaxFactory extends Factory
{
    protected $model = Tax::class;

    public function definition(): array
    {
        // Nine digits: clear of any short code a test types by hand.
        $code = 'T'.fake()->unique()->numberBetween(100000000, 999999999);

        return [
            'code' => $code,
            'name' => 'ضريبة '.$code,
            'rate' => '16.0000',
            'sales_account_id' => fn () => Account::factory()->create(['type' => 'liability', 'normal_balance' => 'credit'])->id,
            'purchase_account_id' => fn () => Account::factory()->create()->id,
        ];
    }
}

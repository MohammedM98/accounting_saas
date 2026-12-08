<?php

namespace Database\Factories;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\ExchangeRate;
use App\Modules\Core\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A rate of the current company (TenantContext set by the test) on 01/03/2026, for a new currency
 * and by a new user unless given; two rates of one currency need explicit dates.
 *
 * @extends Factory<ExchangeRate>
 */
class ExchangeRateFactory extends Factory
{
    protected $model = ExchangeRate::class;

    public function definition(): array
    {
        return ['currency_id' => Currency::factory(), 'rate_date' => '2026-03-01', 'rate' => '3.70000000', 'created_by' => User::factory()];
    }
}

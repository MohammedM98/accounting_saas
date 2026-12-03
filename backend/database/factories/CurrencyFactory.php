<?php

namespace Database\Factories;

use App\Modules\Accounting\Models\Currency;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A currency of the current company (TenantContext set by the test), not the base one.
 *
 * @extends Factory<Currency>
 */
class CurrencyFactory extends Factory
{
    protected $model = Currency::class;

    public function definition(): array
    {
        // X and two letters: never a real code such as ILS, USD or JOD that registration seeds.
        $code = 'X'.strtoupper(fake()->unique()->lexify('??'));

        return ['code' => $code, 'name_ar' => $code, 'name_en' => $code, 'symbol' => $code, 'decimal_places' => 2];
    }

    public function base(): static
    {
        return $this->state(['is_base' => true]);
    }
}

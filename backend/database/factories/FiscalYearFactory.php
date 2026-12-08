<?php

namespace Database\Factories;

use App\Modules\Accounting\Models\FiscalYear;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * The calendar year 2026 of the current company (TenantContext set by the test), with no period;
 * a second year of one company needs its own name and dates.
 *
 * @extends Factory<FiscalYear>
 */
class FiscalYearFactory extends Factory
{
    protected $model = FiscalYear::class;

    public function definition(): array
    {
        return ['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31'];
    }
}

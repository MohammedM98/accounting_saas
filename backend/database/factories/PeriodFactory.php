<?php

namespace Database\Factories;

use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\Period;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * The first period, January 2026, of the current company's year (a new 2026 unless given); a
 * second period of one year needs its own number, name and dates.
 *
 * @extends Factory<Period>
 */
class PeriodFactory extends Factory
{
    protected $model = Period::class;

    public function definition(): array
    {
        return ['fiscal_year_id' => FiscalYear::factory(), 'number' => 1, 'name' => 'كانون الثاني 2026',
            'start_date' => '2026-01-01', 'end_date' => '2026-01-31'];
    }
}

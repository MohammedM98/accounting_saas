<?php

namespace Database\Factories;

use App\Modules\Core\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Tenant> */
class TenantFactory extends Factory
{
    protected $model = Tenant::class;

    /** The other columns take the table's defaults (PS, ILS, ar, Asia/Hebron, active). */
    public function definition(): array
    {
        return ['name' => fake()->company()];
    }
}

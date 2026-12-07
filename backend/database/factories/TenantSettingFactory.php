<?php

namespace Database\Factories;

use App\Modules\Core\Models\TenantSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A setting of the current company (TenantContext set by the test), by default its address.
 *
 * @extends Factory<TenantSetting>
 */
class TenantSettingFactory extends Factory
{
    protected $model = TenantSetting::class;

    public function definition(): array
    {
        return ['key' => 'company_address', 'value' => fake()->address()];
    }
}

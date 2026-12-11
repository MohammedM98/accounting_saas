<?php

namespace Database\Factories;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Trade\Models\CashAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A cash box of the current company in its base currency (a new currency when it has none), on a new
 * final asset account in that currency. bank() gives a bank account with its bank fields.
 *
 * @extends Factory<CashAccount>
 */
class CashAccountFactory extends Factory
{
    protected $model = CashAccount::class;

    public function definition(): array
    {
        return [
            'type' => 'cash',
            'name' => 'صندوق '.fake()->unique()->numberBetween(1000, 9999),
            'currency_id' => fn () => Currency::query()->where('is_base', true)->value('id') ?? Currency::factory()->create()->id,
            'account_id' => fn (array $attributes) => Account::factory()->create(['currency_id' => $attributes['currency_id']])->id,
        ];
    }

    public function bank(): static
    {
        return $this->state(['type' => 'bank', 'bank_name' => 'بنك فلسطين', 'bank_branch' => 'رام الله',
            'account_number' => (string) fake()->numberBetween(100000, 999999), 'iban' => 'PS92PALS000000000400123456702']);
    }
}

<?php

namespace Database\Factories;

use App\Modules\Accounting\Models\Account;
use App\Modules\Trade\Models\Partner;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A customer of the current company (the customer state), on the company's receivables account when
 * it has the seeded chart, otherwise on a new final asset account. supplier() and both() give the
 * other kinds; the side a party does not have stays empty.
 *
 * @extends Factory<Partner>
 */
class PartnerFactory extends Factory
{
    protected $model = Partner::class;

    public function definition(): array
    {
        // Nine digits: clear of any short code a test types by hand.
        $code = 'P'.fake()->unique()->numberBetween(100000000, 999999999);

        return ['code' => $code, 'name' => 'طرف '.$code, 'is_customer' => true, 'is_supplier' => false,
            'receivable_account_id' => fn () => self::control('receivables', 'asset'), 'payable_account_id' => null];
    }

    public function customer(): static
    {
        return $this->state(['is_customer' => true, 'is_supplier' => false,
            'receivable_account_id' => fn () => self::control('receivables', 'asset'), 'payable_account_id' => null]);
    }

    public function supplier(): static
    {
        return $this->state(['is_customer' => false, 'is_supplier' => true, 'receivable_account_id' => null,
            'payable_account_id' => fn () => self::control('payables', 'liability')]);
    }

    public function both(): static
    {
        return $this->state(['is_customer' => true, 'is_supplier' => true, 'receivable_account_id' => fn () => self::control('receivables', 'asset'),
            'payable_account_id' => fn () => self::control('payables', 'liability')]);
    }

    /** The company's system account $key, or a new final account of $type when it has none. */
    private static function control(string $key, string $type): int
    {
        return Account::query()->where('system_key', $key)->value('id')
            ?? Account::factory()->create(['type' => $type, 'normal_balance' => $type === 'asset' ? 'debit' : 'credit'])->id;
    }
}

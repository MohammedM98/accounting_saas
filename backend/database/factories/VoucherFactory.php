<?php

namespace Database\Factories;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Core\Models\User;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Models\Voucher;
use App\Support\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A draft receipt of 100.0000 in cash of the current company dated 10/03/2026 from a new customer into a new
 * cash box, in the base currency (a new currency when it has none); given a cash account, in that account's
 * currency. payment() pays a new supplier; bankTransfer() goes through a new bank, cheque() through no cash
 * account. For another account instead of a party, give partner_id null and counter_account_id.
 *
 * @extends Factory<Voucher>
 */
class VoucherFactory extends Factory
{
    protected $model = Voucher::class;

    public function definition(): array
    {
        return ['type' => 'receipt', 'voucher_date' => '2026-03-10', 'partner_id' => fn () => Partner::factory()->customer()->create()->id,
            'payment_method' => 'cash',
            'currency_id' => function (array $attributes) {
                $cash = $attributes['cash_account_id'] instanceof CashAccount ? $attributes['cash_account_id']->getKey() : $attributes['cash_account_id'];

                return (is_int($cash) ? CashAccount::query()->whereKey($cash)->value('currency_id') : null)
                    ?? Currency::query()->where('is_base', true)->value('id') ?? Currency::factory()->create()->id;
            },
            'cash_account_id' => fn (array $attributes) => CashAccount::factory()->create(['currency_id' => $attributes['currency_id']])->id,
            'exchange_rate' => '1', 'amount' => '100',
            'base_amount' => fn (array $attributes) => Money::mul($attributes['amount'], $attributes['exchange_rate'], 2),
            'created_by' => User::factory()];
    }

    public function receipt(): static
    {
        return $this->state(['type' => 'receipt', 'partner_id' => fn () => Partner::factory()->customer()->create()->id]);
    }

    public function payment(): static
    {
        return $this->state(['type' => 'payment', 'partner_id' => fn () => Partner::factory()->supplier()->create()->id]);
    }

    public function cash(): static
    {
        return $this->state(['payment_method' => 'cash',
            'cash_account_id' => fn (array $attributes) => CashAccount::factory()->create(['currency_id' => $attributes['currency_id']])->id]);
    }

    public function bankTransfer(): static
    {
        return $this->state(['payment_method' => 'bank_transfer',
            'cash_account_id' => fn (array $attributes) => CashAccount::factory()->bank()->create(['currency_id' => $attributes['currency_id']])->id]);
    }

    public function cheque(): static
    {
        return $this->state(['payment_method' => 'cheque', 'cash_account_id' => null]);
    }
}

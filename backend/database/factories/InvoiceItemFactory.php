<?php

namespace Database\Factories;

use App\Modules\Accounting\Models\Account;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\InvoiceItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A line of 1 × 100.0000 with no tax on a new final revenue account, on a new sales draft unless
 * given one (for(), has()), with a line number no other line of the run has. Its amounts are set as given,
 * never calculated: InvoiceCalculator does that (PK-07-P3-01).
 *
 * @extends Factory<InvoiceItem>
 */
class InvoiceItemFactory extends Factory
{
    protected $model = InvoiceItem::class;

    public function definition(): array
    {
        return ['invoice_id' => Invoice::factory(),
            // Unique per test run, so count() lines of one invoice never collide (they are all made before the first is stored).
            'line_no' => fake()->unique()->numberBetween(1, 65535),
            'description' => 'بند '.fake()->numberBetween(1, 999),
            'account_id' => fn () => Account::factory()->create(['type' => 'revenue', 'normal_balance' => 'credit'])->id,
            'quantity' => '1', 'unit_price' => '100', 'line_subtotal' => '100', 'line_total' => '100'];
    }
}

<?php

namespace Database\Factories;

use App\Modules\Accounting\Models\Account;
use App\Modules\Trade\Enums\InvoiceType;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\InvoiceItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A line of 1 × 100.0000 with no tax on a new final revenue account (expense on a purchase or its return), on a new sales draft unless
 * given one (for(), has()), with a line number above every line made before it in the run. Its amounts are set as given,
 * never calculated: InvoiceCalculator does that (PK-07-P3-01).
 *
 * @extends Factory<InvoiceItem>
 */
class InvoiceItemFactory extends Factory
{
    protected $model = InvoiceItem::class;

    private static int $lineNo = 0;

    public function definition(): array
    {
        return ['invoice_id' => Invoice::factory(),
            // Counts up through the run, so count() lines of one invoice never collide (all are made before the first is stored) and keep their order.
            'line_no' => (self::$lineNo++ % 65535) + 1, // wraps within smallint unsigned
            'description' => 'بند '.fake()->numberBetween(1, 999),
            // Revenue on a sale or sales return, expense on a purchase or purchase return (section 7 point 2).
            'account_id' => fn (array $attributes) => in_array(Invoice::query()->whereKey($attributes['invoice_id'])->value('type'), [InvoiceType::Purchase, InvoiceType::PurchaseReturn], true)
                ? Account::factory()->create(['type' => 'expense', 'normal_balance' => 'debit'])->id
                : Account::factory()->create(['type' => 'revenue', 'normal_balance' => 'credit'])->id,
            'quantity' => '1', 'unit_price' => '100', 'line_subtotal' => '100', 'line_total' => '100'];
    }
}

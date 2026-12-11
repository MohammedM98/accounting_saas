<?php

namespace Database\Factories;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Core\Models\User;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\Partner;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A sales draft of the current company dated 10/03/2026 for a new customer, in the base currency (a
 * new currency when it has none), with no line and zero totals. purchase() is a purchase draft for a
 * new supplier; salesReturn() and purchaseReturn() are return drafts of the given invoice, or of a
 * new approved one, with its party and currency.
 *
 * @extends Factory<Invoice>
 */
class InvoiceFactory extends Factory
{
    protected $model = Invoice::class;

    public function definition(): array
    {
        return ['type' => 'sales', 'partner_id' => fn () => Partner::factory()->customer()->create()->id, 'invoice_date' => '2026-03-10',
            'currency_id' => fn () => Currency::query()->where('is_base', true)->value('id') ?? Currency::factory()->create()->id,
            'created_by' => User::factory()];
    }

    public function sales(): static
    {
        return $this->state(['type' => 'sales', 'partner_id' => fn () => Partner::factory()->customer()->create()->id]);
    }

    public function purchase(): static
    {
        return $this->state(['type' => 'purchase', 'partner_id' => fn () => Partner::factory()->supplier()->create()->id]);
    }

    public function salesReturn(?Invoice $original = null): static
    {
        return $this->returnOf('sales_return', $original ?? fn () => Invoice::factory()->sales()->approved()->create());
    }

    public function purchaseReturn(?Invoice $original = null): static
    {
        return $this->returnOf('purchase_return', $original ?? fn () => Invoice::factory()->purchase()->approved()->create());
    }

    /** Approved with a number but no entry and zero totals: an original for return tests only, never for a books:check test (invariant 3 would miss its entry). */
    public function approved(): static
    {
        return $this->state(fn (array $attributes) => ['status' => 'approved',
            'number' => fake()->unique()->numerify('X-2026-#####'), 'approved_at' => now()]);
    }

    /** @param  Invoice|callable(): Invoice  $original */
    private function returnOf(string $type, Invoice|callable $original): static
    {
        return $this->state(function () use ($type, $original) {
            $original = $original instanceof Invoice ? $original : $original();

            return ['type' => $type, 'original_invoice_id' => $original->id, 'partner_id' => $original->partner_id,
                'currency_id' => $original->currency_id, 'exchange_rate' => $original->exchange_rate, 'prices_include_tax' => $original->prices_include_tax];
        });
    }
}

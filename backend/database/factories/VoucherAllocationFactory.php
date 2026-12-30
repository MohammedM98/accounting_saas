<?php

namespace Database\Factories;

use App\Modules\Trade\Enums\VoucherType;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\Voucher;
use App\Modules\Trade\Models\VoucherAllocation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * 50.0000 of a new draft receipt, unless given a voucher (for(), has()), for a new approved invoice of the
 * voucher's party and currency: a sales one for a receipt, a purchase one for a payment. The invoice has
 * zero totals and no entry (InvoiceFactory::approved()), so its paid_amount is not raised either.
 *
 * @extends Factory<VoucherAllocation>
 */
class VoucherAllocationFactory extends Factory
{
    protected $model = VoucherAllocation::class;

    public function definition(): array
    {
        return ['voucher_id' => Voucher::factory(),
            'invoice_id' => function (array $attributes) {
                $voucher = Voucher::query()->whereKey($attributes['voucher_id'])->sole();
                $invoice = $voucher->type === VoucherType::Receipt ? Invoice::factory()->sales() : Invoice::factory()->purchase();

                return $invoice->approved()->create(['partner_id' => $voucher->partner_id, 'currency_id' => $voucher->currency_id])->id;
            },
            'amount' => '50'];
    }
}

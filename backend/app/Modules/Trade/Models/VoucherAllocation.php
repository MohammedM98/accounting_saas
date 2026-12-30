<?php

namespace App\Modules\Trade\Models;

use App\Support\Audited;
use App\Support\BelongsToTenant;
use App\Support\Casts\MoneyCast;
use Database\Factories\VoucherAllocationFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The part of one voucher that settles one invoice, in the currency of both (database section 5).
 * released_amount is the part a reversal or a bounced or returned cheque took back; the services raise it, never input.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $voucher_id
 * @property int $invoice_id
 * @property string $amount
 * @property string $released_amount
 * @property-read Voucher $voucher
 * @property-read Invoice $invoice
 */
#[UseFactory(VoucherAllocationFactory::class)]
class VoucherAllocation extends Model
{
    use Audited;
    use BelongsToTenant;

    /** @use HasFactory<VoucherAllocationFactory> */
    use HasFactory;

    protected $fillable = ['invoice_id', 'amount'];

    /** The database's default, so a new model reads the same before and after it is saved. */
    protected $attributes = ['released_amount' => '0.0000'];

    protected function casts(): array
    {
        return ['voucher_id' => 'integer', 'invoice_id' => 'integer', 'amount' => MoneyCast::class, 'released_amount' => MoneyCast::class];
    }

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}

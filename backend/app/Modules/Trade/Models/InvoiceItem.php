<?php

namespace App\Modules\Trade\Models;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\Tax;
use App\Support\Audited;
use App\Support\BelongsToTenant;
use App\Support\Casts\MoneyCast;
use Database\Factories\InvoiceItemFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of an invoice (database section 5): a description, an account, a quantity, a price and a
 * tax; no product. Its amounts are the server's (V-23, V-25); a return line names its original line.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $invoice_id
 * @property int $line_no
 * @property string $description
 * @property int $account_id
 * @property int|null $cost_center_id
 * @property int|null $original_item_id
 * @property string $quantity
 * @property string $unit_price
 * @property string $discount_amount
 * @property int|null $tax_id
 * @property string $tax_rate
 * @property string $line_subtotal
 * @property string $tax_amount
 * @property string $line_total
 * @property-read Invoice $invoice
 * @property-read Account $account
 * @property-read InvoiceItem|null $originalItem
 */
#[UseFactory(InvoiceItemFactory::class)]
class InvoiceItem extends Model
{
    use Audited;
    use BelongsToTenant;

    /** @use HasFactory<InvoiceItemFactory> */
    use HasFactory;

    protected $fillable = ['line_no', 'description', 'account_id', 'cost_center_id', 'original_item_id', 'quantity', 'unit_price',
        'discount_amount', 'tax_id', 'tax_rate', 'line_subtotal', 'tax_amount', 'line_total'];

    /** The database's defaults, so a new model reads the same before and after it is saved. */
    protected $attributes = ['quantity' => '1.0000', 'discount_amount' => '0.0000', 'tax_rate' => '0.0000', 'tax_amount' => '0.0000'];

    protected function casts(): array
    {
        // quantity is decimal(18,4) like money, so MoneyCast keeps it a four-place string and refuses a float.
        return ['line_no' => 'integer', 'quantity' => MoneyCast::class, 'unit_price' => MoneyCast::class, 'discount_amount' => MoneyCast::class,
            'tax_rate' => 'decimal:4', 'line_subtotal' => MoneyCast::class, 'tax_amount' => MoneyCast::class, 'line_total' => MoneyCast::class,
            'invoice_id' => 'integer', 'account_id' => 'integer', 'cost_center_id' => 'integer', 'original_item_id' => 'integer', 'tax_id' => 'integer'];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<CostCenter, $this> */
    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class);
    }

    /** @return BelongsTo<Tax, $this> */
    public function tax(): BelongsTo
    {
        return $this->belongsTo(Tax::class);
    }

    /**
     * A return line's line of the original invoice.
     *
     * @return BelongsTo<InvoiceItem, $this>
     */
    public function originalItem(): BelongsTo
    {
        return $this->belongsTo(InvoiceItem::class, 'original_item_id');
    }
}

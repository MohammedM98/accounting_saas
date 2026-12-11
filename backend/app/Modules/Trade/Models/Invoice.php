<?php

namespace App\Modules\Trade\Models;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Core\Models\Branch;
use App\Modules\Trade\Enums\InvoiceStatus;
use App\Modules\Trade\Enums\InvoiceType;
use App\Support\Audited;
use App\Support\BelongsToTenant;
use App\Support\Casts\MoneyCast;
use Database\Factories\InvoiceFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One sales or purchase invoice, or a return of one (database section 5). InvoiceService writes it
 * (PK-07-P3): the totals are the server's (set with forceFill from InvoiceCalculator, never filled),
 * the number, status and entry are set at approval. The database cascade removes a deleted draft's
 * items with no audit row each, so InvoiceService::deleteDraft deletes them through their models first (R-11), as
 * PostingService::deleteDraft does a draft's lines. After approval only the voucher, return and cheque services change its status.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int|null $branch_id
 * @property InvoiceType $type
 * @property string|null $number
 * @property InvoiceStatus $status
 * @property int $partner_id
 * @property Carbon $invoice_date
 * @property Carbon|null $due_date
 * @property int $currency_id
 * @property string $exchange_rate
 * @property bool $prices_include_tax
 * @property int|null $original_invoice_id
 * @property string|null $reference
 * @property string|null $notes
 * @property string $subtotal
 * @property string $discount_total
 * @property string $tax_total
 * @property string $total
 * @property string $paid_amount
 * @property string $returned_total
 * @property string $base_total
 * @property int|null $journal_entry_id
 * @property int $created_by
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property-read Partner $partner
 * @property-read Currency $currency
 * @property-read Branch|null $branch
 * @property-read Invoice|null $originalInvoice
 * @property-read JournalEntry|null $journalEntry
 */
#[UseFactory(InvoiceFactory::class)]
class Invoice extends Model
{
    use Audited;
    use BelongsToTenant;

    /** @use HasFactory<InvoiceFactory> */
    use HasFactory;

    /** What a draft's input fills; every total, the number, status, entry and approval are set by the services (V-23). */
    protected $fillable = ['branch_id', 'type', 'partner_id', 'invoice_date', 'due_date', 'currency_id', 'exchange_rate', 'prices_include_tax',
        'original_invoice_id', 'reference', 'notes'];

    /** The database's defaults, so a new model reads the same before and after it is saved. */
    protected $attributes = ['status' => 'draft', 'exchange_rate' => '1.00000000', 'prices_include_tax' => false, 'subtotal' => '0.0000',
        'discount_total' => '0.0000', 'tax_total' => '0.0000', 'total' => '0.0000', 'paid_amount' => '0.0000', 'returned_total' => '0.0000',
        'base_total' => '0.0000'];

    protected function casts(): array
    {
        return ['type' => InvoiceType::class, 'status' => InvoiceStatus::class, 'invoice_date' => 'date:Y-m-d', 'due_date' => 'date:Y-m-d',
            'exchange_rate' => 'decimal:8', 'prices_include_tax' => 'boolean', 'subtotal' => MoneyCast::class, 'discount_total' => MoneyCast::class,
            'tax_total' => MoneyCast::class, 'total' => MoneyCast::class, 'paid_amount' => MoneyCast::class, 'returned_total' => MoneyCast::class,
            'base_total' => MoneyCast::class, 'branch_id' => 'integer', 'partner_id' => 'integer', 'currency_id' => 'integer',
            'original_invoice_id' => 'integer', 'journal_entry_id' => 'integer', 'created_by' => 'integer', 'approved_by' => 'integer',
            'approved_at' => 'datetime'];
    }

    /** @return HasMany<InvoiceItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class)->orderBy('line_no');
    }

    /** @return BelongsTo<Partner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    /** @return BelongsTo<Currency, $this> */
    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * A return's invoice.
     *
     * @return BelongsTo<Invoice, $this>
     */
    public function originalInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'original_invoice_id');
    }

    /**
     * An invoice's returns, drafts included.
     *
     * @return HasMany<Invoice, $this>
     */
    public function returns(): HasMany
    {
        return $this->hasMany(Invoice::class, 'original_invoice_id')->orderBy('id');
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}

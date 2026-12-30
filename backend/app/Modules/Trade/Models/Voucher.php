<?php

namespace App\Modules\Trade\Models;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Trade\Enums\PaymentMethod;
use App\Modules\Trade\Enums\VoucherStatus;
use App\Modules\Trade\Enums\VoucherType;
use App\Support\Audited;
use App\Support\BelongsToTenant;
use App\Support\Casts\MoneyCast;
use Database\Factories\VoucherFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * One receipt or payment voucher (database section 5), from or to a party or another account, never both.
 * VoucherService writes it (PK-08-P3): base_amount, the number, status and entry are the server's, never
 * filled. A posted voucher is undone only by a reversing voucher. The database cascade removes a deleted
 * draft's allocations with no audit row each, so the service deletes them through their models first (R-11).
 *
 * @property int $id
 * @property int $tenant_id
 * @property int|null $branch_id
 * @property VoucherType $type
 * @property string|null $number
 * @property VoucherStatus $status
 * @property Carbon $voucher_date
 * @property int|null $partner_id
 * @property int|null $counter_account_id
 * @property int|null $cash_account_id
 * @property PaymentMethod $payment_method
 * @property int $currency_id
 * @property string $exchange_rate
 * @property string $amount
 * @property string $base_amount
 * @property string|null $description
 * @property string|null $reference
 * @property int|null $journal_entry_id
 * @property int|null $reversal_of_id
 * @property int $created_by
 * @property int|null $posted_by
 * @property Carbon|null $posted_at
 * @property-read Partner|null $partner
 * @property-read Account|null $counterAccount
 * @property-read CashAccount|null $cashAccount
 * @property-read Voucher|null $reversalOf
 * @property-read Voucher|null $reversedBy
 * @property-read JournalEntry|null $journalEntry
 */
#[UseFactory(VoucherFactory::class)]
class Voucher extends Model
{
    use Audited;
    use BelongsToTenant;

    /** @use HasFactory<VoucherFactory> */
    use HasFactory;

    /** What a draft's input fills. */
    protected $fillable = ['branch_id', 'type', 'voucher_date', 'partner_id', 'counter_account_id', 'cash_account_id', 'payment_method',
        'currency_id', 'exchange_rate', 'amount', 'description', 'reference'];

    /** The database's defaults, so a new model reads the same before and after it is saved. */
    protected $attributes = ['status' => 'draft', 'exchange_rate' => '1.00000000'];

    protected function casts(): array
    {
        return ['type' => VoucherType::class, 'status' => VoucherStatus::class, 'payment_method' => PaymentMethod::class, 'voucher_date' => 'date:Y-m-d',
            'exchange_rate' => 'decimal:8', 'amount' => MoneyCast::class, 'base_amount' => MoneyCast::class, 'branch_id' => 'integer',
            'partner_id' => 'integer', 'counter_account_id' => 'integer', 'cash_account_id' => 'integer', 'currency_id' => 'integer',
            'journal_entry_id' => 'integer', 'reversal_of_id' => 'integer', 'created_by' => 'integer', 'posted_by' => 'integer', 'posted_at' => 'datetime'];
    }

    /** @return HasMany<VoucherAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(VoucherAllocation::class)->orderBy('id');
    }

    /** @return BelongsTo<Partner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    /**
     * The other account of a voucher with no party.
     *
     * @return BelongsTo<Account, $this>
     */
    public function counterAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'counter_account_id');
    }

    /** @return BelongsTo<CashAccount, $this> */
    public function cashAccount(): BelongsTo
    {
        return $this->belongsTo(CashAccount::class);
    }

    /**
     * The voucher a reversing voucher undoes.
     *
     * @return BelongsTo<Voucher, $this>
     */
    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(Voucher::class, 'reversal_of_id');
    }

    /**
     * The voucher that undid this one.
     *
     * @return HasOne<Voucher, $this>
     */
    public function reversedBy(): HasOne
    {
        return $this->hasOne(Voucher::class, 'reversal_of_id');
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}

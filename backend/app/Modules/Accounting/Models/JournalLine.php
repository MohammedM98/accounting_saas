<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Trade\Models\Partner;
use App\Support\Audited;
use App\Support\BelongsToTenant;
use App\Support\Casts\MoneyCast;
use Database\Factories\JournalLineFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder;

/**
 * One line of a journal entry (database section 4): its currency, rate and amounts, and the base
 * amounts PostingService writes once at posting (R-06). Only PostingService writes it, inside
 * JournalWriteGuard (R-10); a line of a posted entry never changes (R-02). partner_id (PK-06) is written only by
 * PostingService too (PK-06-P3-06); the lines PK-05 booked on receivables or payables keep it null.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $journal_entry_id
 * @property int $line_no
 * @property int $account_id
 * @property int|null $partner_id
 * @property int|null $cost_center_id
 * @property string|null $description
 * @property int $currency_id
 * @property string $exchange_rate
 * @property string $debit
 * @property string $credit
 * @property string $base_debit
 * @property string $base_credit
 * @property-read JournalEntry $journalEntry
 * @property-read Account $account
 * @property-read Partner|null $partner
 * @property-read CostCenter|null $costCenter
 * @property-read Currency $currency
 */
#[UseFactory(JournalLineFactory::class)]
class JournalLine extends Model
{
    use Audited;
    use BelongsToTenant;
    use GuardsJournalWrites;

    /** @use HasFactory<JournalLineFactory> */
    use HasFactory;

    /** What a user types; line_no and the base amounts are set by PostingService. */
    protected $fillable = ['account_id', 'cost_center_id', 'description', 'currency_id', 'exchange_rate', 'debit', 'credit'];

    /** The database's defaults, so a new model reads the same before and after it is saved. */
    protected $attributes = ['exchange_rate' => '1.00000000', 'debit' => '0.0000', 'credit' => '0.0000', 'base_debit' => '0.0000', 'base_credit' => '0.0000'];

    protected function casts(): array
    {
        return ['line_no' => 'integer', 'exchange_rate' => 'decimal:8', 'debit' => MoneyCast::class, 'credit' => MoneyCast::class,
            'base_debit' => MoneyCast::class, 'base_credit' => MoneyCast::class];
    }

    /**
     * @param  Builder  $query
     * @return JournalBuilder<$this>
     */
    public function newEloquentBuilder($query): JournalBuilder
    {
        return (new JournalBuilder($query))->setModel($this);
    }

    /**
     * The stored status of the line's entry decides, read under the entry's row lock: a line is added
     * to, changed on, moved to or removed from a draft only. Lines go on before the head is posted.
     */
    protected function assertDraft(string $event): void
    {
        $entries = array_unique(array_filter([$event === 'creating' ? null : $this->getOriginal('journal_entry_id'),
            $event === 'deleting' ? null : $this->journal_entry_id]));
        $statuses = JournalEntry::query()->whereKey($entries)->lockForUpdate()->pluck('status');
        if ($statuses->contains(fn (JournalEntryStatus $status) => $status !== JournalEntryStatus::Draft)) {
            throw self::notDraft();
        }
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<Partner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    /** @return BelongsTo<CostCenter, $this> */
    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class);
    }

    /** @return BelongsTo<Currency, $this> */
    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }
}

<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\User;
use App\Support\Audited;
use App\Support\BelongsToTenant;
use App\Support\Casts\MoneyCast;
use Database\Factories\JournalEntryFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

/**
 * The head of one journal entry (database section 4). Only PostingService writes it, inside
 * JournalWriteGuard (R-10). A draft has no number, period or year (database, point 6) and changes
 * freely; a posted entry changes only to status reversed with reversed_by_id (R-02).
 *
 * @property int $id
 * @property int $tenant_id
 * @property int|null $branch_id
 * @property int|null $fiscal_year_id
 * @property int|null $period_id
 * @property string|null $number
 * @property Carbon $entry_date
 * @property JournalEntryType $type
 * @property JournalEntryStatus $status
 * @property string $description
 * @property string|null $reference
 * @property string|null $source_type
 * @property int|null $source_id
 * @property int|null $reversal_of_id
 * @property int|null $reversed_by_id
 * @property string $total_debit
 * @property string $total_credit
 * @property int $created_by
 * @property int|null $posted_by
 * @property Carbon|null $posted_at
 */
#[UseFactory(JournalEntryFactory::class)]
class JournalEntry extends Model
{
    use Audited;
    use BelongsToTenant;
    use GuardsJournalWrites;

    /** @use HasFactory<JournalEntryFactory> */
    use HasFactory;

    /** What a user types; everything else is set by PostingService. */
    protected $fillable = ['branch_id', 'entry_date', 'description', 'reference'];

    /** The database's defaults, so a new model reads the same before and after it is saved. */
    protected $attributes = ['type' => 'manual', 'status' => 'draft', 'total_debit' => '0.0000', 'total_credit' => '0.0000'];

    protected function casts(): array
    {
        return ['entry_date' => 'date:Y-m-d', 'type' => JournalEntryType::class, 'status' => JournalEntryStatus::class,
            'total_debit' => MoneyCast::class, 'total_credit' => MoneyCast::class, 'posted_at' => 'datetime'];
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
     * The stored status decides, read under its row lock, not this model's copy, which may have been read before a post. A
     * posted entry takes only the reversal's two columns together; a reversed one takes nothing.
     */
    protected function assertDraft(string $event): void
    {
        // A new head may be written in any state; the database's checks hold a posted one.
        if ($event === 'creating') {
            return;
        }
        $stored = static::query()->whereKey($this->getOriginal('id'))->lockForUpdate()->value('status');
        if ($stored === JournalEntryStatus::Draft) {
            return;
        }
        $dirty = array_keys($this->getDirty());
        sort($dirty);
        $reversal = $event === 'updating' && $stored === JournalEntryStatus::Posted && $dirty === ['reversed_by_id', 'status']
            && $this->status === JournalEntryStatus::Reversed && $this->reversed_by_id !== null;
        if (! $reversal) {
            throw self::notDraft();
        }
    }

    /**
     * The audit event of a saved change: a draft becoming posted is 'posted', a posted entry becoming reversed 'reversed',
     * any other change 'updated' (PK-05 section 1, Events).
     */
    public function auditUpdateEvent(): string
    {
        return match ([$this->getOriginal('status'), $this->status]) {
            [JournalEntryStatus::Draft, JournalEntryStatus::Posted] => 'posted',
            [JournalEntryStatus::Posted, JournalEntryStatus::Reversed] => 'reversed',
            default => 'updated',
        };
    }

    /** @return HasMany<JournalLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class)->orderBy('line_no');
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<FiscalYear, $this> */
    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    /** @return BelongsTo<Period, $this> */
    public function period(): BelongsTo
    {
        return $this->belongsTo(Period::class);
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_of_id');
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversed_by_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }
}

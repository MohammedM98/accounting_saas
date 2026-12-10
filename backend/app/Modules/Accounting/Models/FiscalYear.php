<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Core\Models\User;
use App\Support\Audited;
use App\Support\BelongsToTenant;
use Database\Factories\FiscalYearFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One fiscal year of a company (database section 4), divided into its periods. Its name is also
 * the series of its document numbers (decision 68). A closed year names its closing entry (V-07).
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $name
 * @property Carbon $start_date
 * @property Carbon $end_date
 * @property FiscalYearStatus $status
 * @property Carbon|null $closed_at
 * @property int|null $closed_by
 * @property int|null $closing_entry_id
 * @property-read User|null $closer
 * @property-read JournalEntry|null $closingEntry
 */
#[UseFactory(FiscalYearFactory::class)]
class FiscalYear extends Model
{
    use Audited;
    use BelongsToTenant;

    /** @use HasFactory<FiscalYearFactory> */
    use HasFactory;

    protected $fillable = ['name', 'start_date', 'end_date'];

    /** The database's default, so a new model reads the same before and after it is saved. */
    protected $attributes = ['status' => 'open'];

    protected function casts(): array
    {
        return ['start_date' => 'date:Y-m-d', 'end_date' => 'date:Y-m-d', 'status' => FiscalYearStatus::class, 'closed_at' => 'datetime'];
    }

    /**
     * The user who closed the year (closed_by).
     *
     * @return BelongsTo<User, $this>
     */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /**
     * The entry that closed the year (closing_entry_id), none when its revenue and expense netted to zero.
     *
     * @return BelongsTo<JournalEntry, $this>
     */
    public function closingEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'closing_entry_id');
    }

    /** The close is audited as closed (PK-05 section 1, Events), any other change as updated. */
    public function auditUpdateEvent(): string
    {
        return $this->getOriginal('status') === FiscalYearStatus::Open && $this->status === FiscalYearStatus::Closed ? 'closed' : 'updated';
    }

    /** @return HasMany<Period, $this> */
    public function periods(): HasMany
    {
        return $this->hasMany(Period::class)->orderBy('number');
    }
}

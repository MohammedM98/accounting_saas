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
 * the series of its document numbers (decision 68). closing_entry_id comes with PK-05.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $name
 * @property Carbon $start_date
 * @property Carbon $end_date
 * @property FiscalYearStatus $status
 * @property Carbon|null $closed_at
 * @property int|null $closed_by
 * @property-read User|null $closer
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

    /** @return HasMany<Period, $this> */
    public function periods(): HasMany
    {
        return $this->hasMany(Period::class)->orderBy('number');
    }
}

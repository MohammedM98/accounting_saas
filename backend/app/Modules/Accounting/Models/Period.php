<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Accounting\Enums\PeriodStatus;
use App\Modules\Core\Models\User;
use App\Support\Audited;
use App\Support\BelongsToTenant;
use Database\Factories\PeriodFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One month of a fiscal year (database section 4), numbered 1 to 12 and named by its month and the
 * calendar year of its start, «كانون الثاني 2027» (decision 81). A locked period accepts nothing.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $fiscal_year_id
 * @property int $number
 * @property string $name
 * @property Carbon $start_date
 * @property Carbon $end_date
 * @property PeriodStatus $status
 * @property Carbon|null $locked_at
 * @property int|null $locked_by
 * @property-read User|null $locker
 */
#[UseFactory(PeriodFactory::class)]
class Period extends Model
{
    use Audited;
    use BelongsToTenant;

    /** @use HasFactory<PeriodFactory> */
    use HasFactory;

    protected $fillable = ['fiscal_year_id', 'number', 'name', 'start_date', 'end_date'];

    /** The database's default, so a new model reads the same before and after it is saved. */
    protected $attributes = ['status' => 'open'];

    protected function casts(): array
    {
        return ['number' => 'integer', 'start_date' => 'date:Y-m-d', 'end_date' => 'date:Y-m-d', 'status' => PeriodStatus::class, 'locked_at' => 'datetime'];
    }

    /**
     * The user who locked the period (locked_by).
     *
     * @return BelongsTo<User, $this>
     */
    public function locker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }

    /** @return BelongsTo<FiscalYear, $this> */
    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }
}

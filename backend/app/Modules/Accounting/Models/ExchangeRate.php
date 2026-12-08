<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Core\Models\User;
use App\Support\Audited;
use App\Support\BelongsToTenant;
use Database\Factories\ExchangeRateFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The rate of one foreign currency on one date (database section 4): one unit of the currency is
 * this many units of the base currency, a string with eight decimals, never a float (R-09).
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $currency_id
 * @property Carbon $rate_date
 * @property string $rate
 * @property int $created_by
 * @property Carbon|null $updated_at
 * @property-read User|null $creator
 */
#[UseFactory(ExchangeRateFactory::class)]
class ExchangeRate extends Model
{
    use Audited;
    use BelongsToTenant;

    /** @use HasFactory<ExchangeRateFactory> */
    use HasFactory;

    protected $fillable = ['currency_id', 'rate_date', 'rate', 'created_by'];

    protected function casts(): array
    {
        return ['rate_date' => 'date:Y-m-d', 'rate' => 'decimal:8'];
    }

    /** @return BelongsTo<Currency, $this> */
    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    /**
     * The user who entered the rate.
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

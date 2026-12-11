<?php

namespace App\Modules\Accounting\Models;

use App\Support\Audited;
use App\Support\BelongsToTenant;
use Database\Factories\TaxFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One tax rate of a company with its two accounts (database section 4): the output tax on sales, the
 * input tax on purchases. The rate is a percent from 0 to 100, a four-place string; is_active is
 * switched by its own service methods (PK-06-P3-02), never filled.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $code
 * @property string $name
 * @property string $rate
 * @property int $sales_account_id
 * @property int $purchase_account_id
 * @property bool $is_active
 */
#[UseFactory(TaxFactory::class)]
class Tax extends Model
{
    use Audited;
    use BelongsToTenant;

    /** @use HasFactory<TaxFactory> */
    use HasFactory;

    protected $fillable = ['code', 'name', 'rate', 'sales_account_id', 'purchase_account_id'];

    /** The database's default, so a new model reads the same before and after it is saved. */
    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['rate' => 'decimal:4', 'sales_account_id' => 'integer', 'purchase_account_id' => 'integer', 'is_active' => 'boolean'];
    }

    /** @return BelongsTo<Account, $this> */
    public function salesAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'sales_account_id');
    }

    /** @return BelongsTo<Account, $this> */
    public function purchaseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'purchase_account_id');
    }
}

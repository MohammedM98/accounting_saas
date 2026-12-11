<?php

namespace App\Modules\Trade\Models;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Core\Models\Branch;
use App\Modules\Trade\Enums\CashAccountType;
use App\Support\Audited;
use App\Support\BelongsToTenant;
use Database\Factories\CashAccountFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One cash box or bank account of a company (database section 5), tied to one final asset account of
 * its chart (its ledger) in its own currency. V-19 is checked by its service (PK-06-P3-05); the
 * database keeps one cash account per ledger. is_active is switched by the service, never filled.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int|null $branch_id
 * @property CashAccountType $type
 * @property string $name
 * @property int $account_id
 * @property int $currency_id
 * @property string|null $bank_name
 * @property string|null $bank_branch
 * @property string|null $account_number
 * @property string|null $iban
 * @property bool $is_active
 * @property-read Account $account
 * @property-read Currency $currency
 * @property-read Branch|null $branch
 */
#[UseFactory(CashAccountFactory::class)]
class CashAccount extends Model
{
    use Audited;
    use BelongsToTenant;

    /** @use HasFactory<CashAccountFactory> */
    use HasFactory;

    protected $fillable = ['branch_id', 'type', 'name', 'account_id', 'currency_id', 'bank_name', 'bank_branch', 'account_number', 'iban'];

    /** The database's default, so a new model reads the same before and after it is saved. */
    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['type' => CashAccountType::class, 'branch_id' => 'integer', 'account_id' => 'integer', 'currency_id' => 'integer', 'is_active' => 'boolean'];
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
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
}

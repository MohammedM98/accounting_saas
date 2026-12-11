<?php

namespace App\Modules\Trade\Models;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Support\ControlAccounts;
use App\Support\Audited;
use App\Support\BelongsToTenant;
use App\Support\Casts\MoneyCast;
use Database\Factories\PartnerFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One customer, supplier or both of a company (database section 5), with the control account each of
 * its kinds posts to. credit_limit is a four-place string or null (no limit); is_active is switched by
 * its own service methods (PK-06-P3-03), never filled.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $code
 * @property string $name
 * @property bool $is_customer
 * @property bool $is_supplier
 * @property string|null $tax_number
 * @property string|null $phone
 * @property string|null $email
 * @property string|null $address
 * @property int|null $currency_id
 * @property int|null $receivable_account_id
 * @property int|null $payable_account_id
 * @property string|null $credit_limit
 * @property int|null $payment_terms_days
 * @property string|null $notes
 * @property bool $is_active
 * @property-read Account|null $receivableAccount
 * @property-read Account|null $payableAccount
 * @property-read Currency|null $currency
 */
#[UseFactory(PartnerFactory::class)]
class Partner extends Model
{
    use Audited;
    use BelongsToTenant;

    /** @use HasFactory<PartnerFactory> */
    use HasFactory;

    protected $fillable = ['code', 'name', 'is_customer', 'is_supplier', 'tax_number', 'phone', 'email', 'address', 'currency_id',
        'receivable_account_id', 'payable_account_id', 'credit_limit', 'payment_terms_days', 'notes'];

    /** The database's defaults, so a new model reads the same before and after it is saved. */
    protected $attributes = ['is_customer' => false, 'is_supplier' => false, 'is_active' => true];

    /** A saved or deleted party may change which accounts are control accounts (ControlAccounts). */
    protected static function booted(): void
    {
        $forget = fn (self $partner) => app(ControlAccounts::class)->forget($partner->tenant_id);
        static::saved($forget);
        static::deleted($forget);
    }

    protected function casts(): array
    {
        return ['is_customer' => 'boolean', 'is_supplier' => 'boolean', 'currency_id' => 'integer', 'receivable_account_id' => 'integer',
            'payable_account_id' => 'integer', 'credit_limit' => MoneyCast::class, 'payment_terms_days' => 'integer', 'is_active' => 'boolean'];
    }

    /** @return BelongsTo<Account, $this> */
    public function receivableAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'receivable_account_id');
    }

    /** @return BelongsTo<Account, $this> */
    public function payableAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'payable_account_id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }
}

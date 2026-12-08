<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\NormalBalance;
use App\Support\Audited;
use App\Support\BelongsToTenant;
use Database\Factories\AccountFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One account of a company's chart, a tree (database section 4). Only a final account
 * (is_group false) takes lines; a group never carries a system key (conventions C7). level is set by
 * the service from the tree; is_active is switched by its own service methods, never filled.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int|null $parent_id
 * @property string $code
 * @property string $name_ar
 * @property string|null $name_en
 * @property AccountType $type
 * @property NormalBalance $normal_balance
 * @property bool $is_group
 * @property int $level
 * @property int|null $currency_id
 * @property string|null $system_key
 * @property bool $is_active
 */
#[UseFactory(AccountFactory::class)]
class Account extends Model
{
    use Audited;
    use BelongsToTenant;

    /** @use HasFactory<AccountFactory> */
    use HasFactory;

    protected $fillable = ['parent_id', 'code', 'name_ar', 'name_en', 'type', 'normal_balance', 'is_group', 'level', 'currency_id', 'system_key'];

    /** The database's defaults, so a new model reads the same before and after it is saved. */
    protected $attributes = ['is_group' => false, 'level' => 1, 'is_active' => true];

    protected function casts(): array
    {
        return ['type' => AccountType::class, 'normal_balance' => NormalBalance::class, 'is_group' => 'boolean', 'level' => 'integer', 'is_active' => 'boolean'];
    }

    /** @return BelongsTo<Account, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'parent_id');
    }

    /** @return HasMany<Account, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(Account::class, 'parent_id')->orderBy('code');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }
}

<?php

namespace App\Modules\Accounting\Models;

use App\Support\Audited;
use App\Support\BelongsToTenant;
use Database\Factories\CostCenterFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One cost center of a company, an optional tag on a line, a tree like the accounts (database
 * section 4). Lines name only a final (is_group false), active center; is_active is switched by its
 * own service methods, never filled.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int|null $parent_id
 * @property string $code
 * @property string $name
 * @property bool $is_group
 * @property bool $is_active
 */
#[UseFactory(CostCenterFactory::class)]
class CostCenter extends Model
{
    use Audited;
    use BelongsToTenant;

    /** @use HasFactory<CostCenterFactory> */
    use HasFactory;

    protected $fillable = ['parent_id', 'code', 'name', 'is_group'];

    /** The database's defaults, so a new model reads the same before and after it is saved. */
    protected $attributes = ['is_group' => false, 'is_active' => true];

    protected function casts(): array
    {
        return ['parent_id' => 'integer', 'is_group' => 'boolean', 'is_active' => 'boolean'];
    }

    /** @return BelongsTo<CostCenter, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class, 'parent_id');
    }

    /** @return HasMany<CostCenter, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(CostCenter::class, 'parent_id')->orderBy('code');
    }
}

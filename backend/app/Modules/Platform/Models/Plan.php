<?php

namespace App\Modules\Platform\Models;

use App\Support\Audited;
use Database\Factories\PlanFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One subscription plan the platform sells (database section 3). A global table: no company scope.
 * Audited as the platform's: AuditLogger writes its rows with tenant_id NULL, even inside a company
 * context.
 *
 * @property int $id
 * @property string $code
 * @property string $name_ar
 * @property string $price_monthly
 * @property string $price_yearly
 * @property string $currency_code
 * @property int|null $max_users NULL = no limit
 * @property int|null $max_branches NULL = no limit
 * @property array<string, mixed>|null $features
 * @property int $trial_days
 * @property bool $is_active
 */
#[UseFactory(PlanFactory::class)]
class Plan extends Model
{
    use Audited;

    /** @use HasFactory<PlanFactory> */
    use HasFactory;

    protected $fillable = ['code', 'name_ar', 'price_monthly', 'price_yearly', 'currency_code', 'max_users', 'max_branches',
        'features', 'trial_days', 'is_active'];

    protected function casts(): array
    {
        return ['price_monthly' => 'decimal:4', 'price_yearly' => 'decimal:4', 'max_users' => 'integer', 'max_branches' => 'integer',
            'features' => 'array', 'trial_days' => 'integer', 'is_active' => 'boolean'];
    }
}

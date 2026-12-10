<?php

namespace App\Modules\Platform\Models;

use App\Modules\Core\Models\Tenant;
use App\Modules\Platform\Enums\BillingCycle;
use App\Modules\Platform\Enums\SubscriptionStatus;
use App\Support\Audited;
use App\Support\BelongsToTenant;
use App\Support\TenantBuilder;
use Database\Factories\SubscriptionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One period of a company's subscription to a plan (database section 3). A renewal or a plan change
 * adds a row; the one current row has is_current (one per company, current_marker).
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $plan_id
 * @property SubscriptionStatus $status
 * @property BillingCycle|null $billing_cycle
 * @property Carbon $starts_at
 * @property Carbon|null $trial_ends_at
 * @property Carbon|null $current_period_ends_at
 * @property Carbon|null $suspended_at
 * @property string|null $notes
 * @property bool $is_current
 * @property-read Plan $plan
 * @property-read Tenant $tenant
 */
#[UseFactory(SubscriptionFactory::class)]
class Subscription extends Model
{
    use Audited;
    use BelongsToTenant;

    /** @use HasFactory<SubscriptionFactory> */
    use HasFactory;

    /**
     * The platform owner's note never reaches the company's own audit log (S5 SB-08).
     *
     * @var list<string>
     */
    protected array $auditExcept = ['notes'];

    protected $fillable = ['plan_id', 'status', 'billing_cycle', 'starts_at', 'trial_ends_at', 'current_period_ends_at',
        'suspended_at', 'notes', 'is_current'];

    protected function casts(): array
    {
        return ['status' => SubscriptionStatus::class, 'billing_cycle' => BillingCycle::class, 'starts_at' => 'datetime',
            'trial_ends_at' => 'datetime', 'current_period_ends_at' => 'datetime', 'suspended_at' => 'datetime',
            'is_current' => 'boolean'];
    }

    /**
     * Every company's rows, for the platform owner's services and queries only (R-08 allow-list):
     * the platform routes never set a company context (conventions C3).
     *
     * @return TenantBuilder<static>
     */
    public static function forPlatform(): TenantBuilder
    {
        return static::query()->withoutGlobalScope('tenant');
    }

    /** @return BelongsTo<Tenant, $this> the company (a global table: the platform owner reads its name) */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }
}

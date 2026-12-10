<?php

namespace App\Support;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Platform\Models\Plan;
use App\Modules\Platform\Models\Subscription;
use App\Support\Exceptions\ApiException;

/**
 * The plan's limits (V-32, plans.max_users and max_branches; rules section 7, point 16). Called inside
 * the caller's transaction and before its own lock on the users or branches: takes the company's
 * tenants row FOR UPDATE first, the row SubscriptionService takes (decision 94's order), so an added
 * user and a paid period on a lower plan never both pass. NULL = no limit; a company with no current
 * subscription row is read-only (V-33) and refused before it gets here, so it has no limit here.
 */
class PlanLimits
{
    public function __construct(private readonly TenantContext $context) {}

    public function assertCanAddUser(): void
    {
        $max = $this->plan()?->max_users;
        if ($max !== null && User::query()->where('is_active', true)->count() >= $max) {
            throw new ApiException('plan_limit_reached', 409);
        }
    }

    public function assertCanAddBranch(): void
    {
        $max = $this->plan()?->max_branches;
        if ($max !== null && Branch::query()->where('is_active', true)->count() >= $max) {
            throw new ApiException('plan_limit_reached', 409);
        }
    }

    /**
     * The company's tenants row FOR UPDATE, for a caller that must lock before it knows whether it adds
     * anything (a switch-on reads the row's state under its own lock); taking it twice in one
     * transaction waits for nothing.
     */
    public function lockCompany(): void
    {
        Tenant::query()->lockForUpdate()->findOrFail($this->context->id(), ['id']);
    }

    /** The company's current plan, read under the lock on its tenants row (never a cached row). */
    private function plan(): ?Plan
    {
        $this->lockCompany();

        return Subscription::query()->with('plan')->where('is_current', true)->first()?->plan;
    }
}

<?php

namespace App\Support;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Platform\Models\Subscription;
use App\Support\Exceptions\ApiException;

/**
 * The plan's limits (V-32, plans.max_users and max_branches; rules section 7, point 16), inside the
 * caller's transaction. The caller takes lockCompany() first (BranchService the same row FOR UPDATE, decision 163),
 * then its own lock on the users or branches, then asks (decision 94's order, decision 100). The company's tenants row is taken FOR
 * SHARE: it waits for SubscriptionService, which takes it FOR UPDATE, so an added user and a paid
 * period on a lower plan never both pass, while the shared lock that every insert of the company's
 * rows takes for its tenant_id key never waits for it. The count comes after the caller's lock, so
 * two adds count one after the other. NULL = no limit; a company with no current subscription row
 * is read-only (V-33) and refused before it gets here, so it has no limit here.
 */
class PlanLimits
{
    public function __construct(private readonly TenantContext $context) {}

    public function lockCompany(): void
    {
        Tenant::query()->sharedLock()->findOrFail($this->context->id(), ['id']);
    }

    public function assertCanAddUser(): void
    {
        $this->assertRoom('max_users', User::query()->where('is_active', true)->count(...));
    }

    public function assertCanAddBranch(): void
    {
        $this->assertRoom('max_branches', Branch::query()->where('is_active', true)->count(...));
    }

    /** @param  callable(): int  $active  the count, run only when the plan has a limit */
    private function assertRoom(string $limit, callable $active): void
    {
        $this->lockCompany(); // already held when the caller kept the order; the plan is read under it either way
        $max = Subscription::query()->with('plan')->where('is_current', true)->first()?->plan?->{$limit};
        if ($max !== null && $active() >= $max) {
            throw new ApiException('plan_limit_reached', 409);
        }
    }
}

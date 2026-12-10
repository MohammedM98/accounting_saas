<?php

namespace App\Modules\Platform\Queries;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Platform\Models\Plan;
use App\Modules\Platform\Models\Subscription;
use App\Modules\Platform\Services\CurrentSubscription;
use App\Support\TenantContext;
use Illuminate\Support\Collection;

/**
 * What GET /api/v1/subscription shows the company (S5-01): its current row, the active users and
 * branches V-32 counts, the active plans by monthly price and its earlier rows newest first. Read in
 * the company's context, so every row is the company's own (R-08).
 */
final class SubscriptionPage
{
    public ?Subscription $current;

    public string $timezone;

    public int $usersCount;

    public int $branchesCount;

    /** @var Collection<int, Plan> */
    public Collection $plans;

    /** @var Collection<int, Subscription> */
    public Collection $history;

    public function __construct(CurrentSubscription $subscriptions, TenantContext $context)
    {
        $this->current = $subscriptions->for($context->id());
        $this->timezone = Tenant::query()->whereKey($context->id())->value('timezone');
        $this->usersCount = User::query()->where('is_active', true)->count();
        $this->branchesCount = Branch::query()->where('is_active', true)->count();
        $this->plans = Plan::query()->where('is_active', true)->orderBy('price_monthly')->orderBy('id')->get();
        $this->history = Subscription::query()->with('plan')->where('is_current', false)
            ->orderByDesc('starts_at')->orderByDesc('id')->get();
    }
}

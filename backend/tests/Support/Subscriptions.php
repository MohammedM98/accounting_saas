<?php

namespace Tests\Support;

use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Platform\Enums\BillingCycle;
use App\Modules\Platform\Models\Plan;
use App\Modules\Platform\Services\CurrentSubscription;
use App\Modules\Platform\Services\SubscriptionService;

/**
 * Decision 96: a test that moves the clock past a company's 14-day trial and then writes records a paid
 * period first, as the platform owner does on S5-06, so V-33 does not refuse its writes.
 */
final class Subscriptions
{
    /**
     * A yearly paid period on the company's current plan (starter when it has none), from today to $date
     * (Y-m-d, the last covered day, after today) through SubscriptionService::recordPaidPeriod.
     */
    public static function paidThrough(Tenant $tenant, string $date): void
    {
        $planId = app(CurrentSubscription::class)->for($tenant->id)->plan_id ?? Plan::query()->where('code', 'starter')->value('id');
        app(SubscriptionService::class)->recordPaidPeriod($tenant,
            ['plan_id' => $planId, 'billing_cycle' => BillingCycle::Yearly->value, 'current_period_ends_at' => $date]);
    }

    /** A yearly paid period on $plan from today to a year ahead for the company of $user: its limits become the plan's (V-32). */
    public static function onPlan(User $user, Plan $plan): void
    {
        app(SubscriptionService::class)->recordPaidPeriod(Tenant::query()->findOrFail($user->tenant_id), ['plan_id' => $plan->id,
            'billing_cycle' => BillingCycle::Yearly->value, 'current_period_ends_at' => now()->addYear()->format('Y-m-d')]);
    }
}

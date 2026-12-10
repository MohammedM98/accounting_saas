<?php

namespace Database\Factories;

use App\Modules\Platform\Enums\BillingCycle;
use App\Modules\Platform\Enums\SubscriptionStatus;
use App\Modules\Platform\Models\Plan;
use App\Modules\Platform\Models\Subscription;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * The current row of the current company (TenantContext set by the test): a 14-day trial from now on
 * a new plan unless given. A second current row of one company needs the first switched off.
 *
 * @extends Factory<Subscription>
 */
class SubscriptionFactory extends Factory
{
    protected $model = Subscription::class;

    public function definition(): array
    {
        return ['plan_id' => Plan::factory(), 'status' => SubscriptionStatus::Trial, 'starts_at' => now(),
            'trial_ends_at' => now()->addDays(14), 'is_current' => true];
    }

    /** A paid period from now, a month or a year long. */
    public function active(BillingCycle $cycle): static
    {
        return $this->state(['status' => SubscriptionStatus::Active, 'billing_cycle' => $cycle, 'trial_ends_at' => null,
            'current_period_ends_at' => $cycle === BillingCycle::Monthly ? now()->addMonth() : now()->addYear()]);
    }
}

<?php

namespace Database\Factories;

use App\Modules\Core\Models\Tenant;
use App\Modules\Platform\Enums\BillingCycle;
use App\Modules\Platform\Enums\SubscriptionStatus;
use App\Modules\Platform\Models\Plan;
use App\Modules\Platform\Models\Subscription;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * The current row of the current company (TenantContext set by the test): a 14-day trial from now on
 * a new plan unless given. A second current row of one company needs the first switched off. Ends are
 * stored as production stores them: the local midnight after the last covered day (PK-10 section 1).
 *
 * @extends Factory<Subscription>
 */
class SubscriptionFactory extends Factory
{
    protected $model = Subscription::class;

    public function definition(): array
    {
        return ['plan_id' => Plan::factory(), 'status' => SubscriptionStatus::Trial, 'starts_at' => now(),
            'trial_ends_at' => fn () => self::endAfter(fn (Carbon $today) => $today->addDays(14)), 'is_current' => true];
    }

    /** A paid period from now, a month or a year long. */
    public function active(BillingCycle $cycle): static
    {
        return $this->state(['status' => SubscriptionStatus::Active, 'billing_cycle' => $cycle, 'trial_ends_at' => null,
            'current_period_ends_at' => fn () => self::endAfter(fn (Carbon $today) => $cycle === BillingCycle::Monthly
                ? $today->addMonthNoOverflow()->subDay() : $today->addYearNoOverflow()->subDay())]);
    }

    /**
     * The UTC moment of the company's local midnight after the last covered day $lastDay gives.
     *
     * @param  callable(Carbon): Carbon  $lastDay
     */
    private static function endAfter(callable $lastDay): Carbon
    {
        $timezone = Tenant::findOrFail(app(TenantContext::class)->id())->timezone;

        return $lastDay(Carbon::now($timezone)->startOfDay())->addDay()->utc();
    }
}

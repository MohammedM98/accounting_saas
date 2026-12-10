<?php

namespace App\Modules\Platform\Services;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Platform\Enums\BillingCycle;
use App\Modules\Platform\Enums\SubscriptionStatus;
use App\Modules\Platform\Models\Plan;
use App\Modules\Platform\Models\Subscription;
use App\Support\AuditLogger;
use App\Support\Exceptions\ApiException;
use App\Support\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Every change to a company's subscription (PK-10 section 1). One transaction each, the company's
 * tenants row taken first FOR UPDATE (decision 94's order; the row PlanLimits takes), then its rows:
 * the current one switched off and the new one added as current. The model's audit writes the
 * company's own row without the notes (S5 SB-08); each change also writes a platform row, notes
 * included. A date typed for an end means the end of that day in the company's time zone, stored as
 * the UTC moment of the next local midnight; a typed start, that day's local midnight.
 */
final class SubscriptionService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly CurrentSubscription $current,
        private readonly AuditLogger $audit,
    ) {}

    /** The trial of a new company on the registration plan, for its trial_days (registration's StartTrial). */
    public function startTrial(Tenant $t): Subscription
    {
        $code = config('platform.default_plan');
        $plan = Plan::query()->where('code', $code)->first();
        if ($plan === null || $plan->trial_days < 1) {
            // A server fault: the plan's migration and PlanService keep it present with a trial of 1 day or more.
            throw new RuntimeException("The registration plan platform.default_plan ({$code}) is missing or has no trial days.");
        }

        return $this->change($t, function (Tenant $t, ?Subscription $old) use ($plan): Subscription {
            $lastDay = Carbon::now($t->timezone)->startOfDay()->addDays($plan->trial_days)->format('Y-m-d');

            return $this->add($t, $old, ['plan_id' => $plan->id, 'status' => SubscriptionStatus::Trial,
                'starts_at' => Carbon::now(), 'trial_ends_at' => self::endOf($t, $lastDay)]);
        });
    }

    /**
     * A paid period recorded by the platform owner (S5-06).
     *
     * @param  array{plan_id: int, billing_cycle: string, starts_at?: string|null, current_period_ends_at: string, notes?: string|null}  $data  dates as Y-m-d
     */
    public function recordPaidPeriod(Tenant $t, array $data): Subscription
    {
        return $this->change($t, function (Tenant $t, ?Subscription $old) use ($data): Subscription {
            $plan = Plan::query()->find($data['plan_id']);
            if ($plan === null || ! $plan->is_active) {
                throw self::invalid('plan_id', 'plan_inactive');
            }
            $this->assertWithinLimits($plan);

            // While a paid period runs, the next one starts at its stored end: no day falls between them,
            // and a running period is never cut short. Otherwise it starts now, or on a typed day not
            // after today (a payment recorded late); never later, which would leave days unpaid but writable.
            $runningEnd = $old?->status === SubscriptionStatus::Active && $old->current_period_ends_at?->isFuture()
                ? $old->current_period_ends_at->copy() : null;
            $startsAt = $runningEnd ?? Carbon::now();
            if (($data['starts_at'] ?? null) !== null) {
                $typed = Carbon::parse($data['starts_at'], $t->timezone)->startOfDay()->utc();
                if ($runningEnd !== null ? ! $typed->equalTo($runningEnd) : $typed->greaterThan(Carbon::now())) {
                    throw self::invalid('starts_at', 'period_start');
                }
                $startsAt = $typed;
            }
            $endsAt = self::endOf($t, $data['current_period_ends_at']);
            if (! $endsAt->greaterThan($startsAt) || ! $endsAt->greaterThan(self::endOf($t, Carbon::now($t->timezone)->format('Y-m-d')))) {
                throw self::invalid('current_period_ends_at', 'period_end');
            }

            return $this->add($t, $old, ['plan_id' => $plan->id, 'status' => SubscriptionStatus::Active,
                'billing_cycle' => BillingCycle::from($data['billing_cycle']), 'starts_at' => $startsAt,
                'current_period_ends_at' => $endsAt, 'notes' => $data['notes'] ?? null]);
        });
    }

    /** A longer trial, only for a company that never had a paid row (S5-06, lookahead Q-10-06). */
    public function extendTrial(Tenant $t, string $endsAt): Subscription
    {
        return $this->change($t, function (Tenant $t, ?Subscription $old) use ($endsAt): Subscription {
            $end = self::endOf($t, $endsAt);
            $currentEnd = $old->trial_ends_at ?? $old?->current_period_ends_at;
            // A paid row keeps its billing cycle after it expired or was suspended; a trial never has one.
            // A suspended company stays suspended: an extension never lifts it.
            if ($old?->status === SubscriptionStatus::Suspended
                || Subscription::query()->where(fn ($q) => $q->where('status', SubscriptionStatus::Active)->orWhereNotNull('billing_cycle'))->exists()
                || ! $end->greaterThan(self::endOf($t, Carbon::now($t->timezone)->format('Y-m-d')))
                || ($currentEnd !== null && ! $end->greaterThan($currentEnd))) {
                throw self::invalid('trial_ends_at', 'trial_extension');
            }
            $planId = $old->plan_id ?? Plan::query()->where('code', config('platform.default_plan'))->value('id');

            return $this->add($t, $old, ['plan_id' => $planId, 'status' => SubscriptionStatus::Trial,
                'starts_at' => Carbon::now(), 'trial_ends_at' => $end]);
        });
    }

    /** Suspends the current row for non-payment; the note goes to the platform's audit row. */
    public function suspend(Tenant $t, ?string $notes): Subscription
    {
        return $this->change($t, function (Tenant $t, ?Subscription $old) use ($notes): Subscription {
            if ($old === null || in_array($old->status, [SubscriptionStatus::Suspended, SubscriptionStatus::Expired], true)) {
                throw self::invalid('status', 'subscription_not_running');
            }

            return $this->update($old, ['status' => SubscriptionStatus::Suspended, 'suspended_at' => Carbon::now()], $notes);
        });
    }

    /**
     * Turns every trial past trial_ends_at and paid period past current_period_ends_at into expired,
     * one company at a time under its lock, the row read again there: a renewal recorded meanwhile
     * is never expired. Returns the number expired.
     */
    public function expireDue(): int
    {
        $tenantIds = Subscription::forPlatform()->where('is_current', true)
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('status', SubscriptionStatus::Trial)->where('trial_ends_at', '<=', Carbon::now()))
                ->orWhere(fn ($q) => $q->where('status', SubscriptionStatus::Active)->where('current_period_ends_at', '<=', Carbon::now())))
            ->pluck('tenant_id');

        $expired = 0;
        foreach ($tenantIds as $tenantId) {
            $tenant = Tenant::query()->find((int) $tenantId);
            // One company that fails (a lock wait timeout) is reported and the others still expire;
            // V-33 already refuses its writes by its end date until the next hour.
            $expired += $tenant === null ? 0 : (int) rescue(fn () => $this->change($tenant, function (Tenant $t, ?Subscription $old): int {
                if ($old === null || ! in_array($old->status, [SubscriptionStatus::Trial, SubscriptionStatus::Active], true)
                    || ! CurrentSubscription::readOnly($old)) {
                    return 0;
                }
                $this->update($old, ['status' => SubscriptionStatus::Expired], null);

                return 1;
            }), 0);
        }

        return $expired;
    }

    /**
     * Runs $fn in one transaction as the company, its tenants row locked first, with its current row
     * read under that lock.
     *
     * @template T
     *
     * @param  callable(Tenant, ?Subscription): T  $fn
     * @return T
     */
    private function change(Tenant $t, callable $fn): mixed
    {
        $this->current->forget($t->id);
        try {
            return DB::transaction(fn () => $this->context->run($t->id, function () use ($t, $fn) {
                $locked = Tenant::query()->lockForUpdate()->findOrFail($t->id);
                $old = Subscription::query()->where('is_current', true)->lockForUpdate()->first();

                return $fn($locked, $old);
            }));
        } finally {
            $this->current->forget($t->id);
        }
    }

    /** @param  array<string, mixed>  $values */
    private function add(Tenant $t, ?Subscription $old, array $values): Subscription
    {
        $old?->update(['is_current' => false]);
        $row = Subscription::create([...$values, 'is_current' => true]);
        $this->audit->platformEvent('created', $row, null, self::values($row));

        return $row->load('plan');
    }

    /** @param  array<string, mixed>  $values */
    private function update(Subscription $row, array $values, ?string $notes): Subscription
    {
        $old = self::values($row);
        $row->update($values);
        $this->audit->platformEvent('updated', $row, array_intersect_key($old, $values),
            [...array_intersect_key(self::values($row), $values), ...($notes === null ? [] : ['notes' => $notes])]);

        return $row->load('plan');
    }

    /** @return array<string, mixed> the row's values for the platform's audit row, notes included */
    private static function values(Subscription $row): array
    {
        return collect($row->only(['tenant_id', 'plan_id', 'status', 'billing_cycle', 'starts_at', 'trial_ends_at',
            'current_period_ends_at', 'suspended_at', 'notes', 'is_current']))
            ->map(fn ($v) => $v instanceof \BackedEnum ? $v->value : ($v instanceof \DateTimeInterface ? Carbon::instance($v)->utc()->toJSON() : $v))
            ->all();
    }

    /** V-32: the company's active users and branches within the plan's limits (NULL = no limit). */
    private function assertWithinLimits(Plan $plan): void
    {
        if (($plan->max_users !== null && User::query()->where('is_active', true)->count() > $plan->max_users)
            || ($plan->max_branches !== null && Branch::query()->where('is_active', true)->count() > $plan->max_branches)) {
            throw new ApiException('plan_limit_reached', 409);
        }
    }

    /** The UTC moment of the company's local midnight after the day $date (Y-m-d). */
    private static function endOf(Tenant $t, string $date): Carbon
    {
        return Carbon::parse($date, $t->timezone)->startOfDay()->addDay()->utc();
    }

    /** validation_failed on $field with the Arabic line $key of lang/ar/errors.php. */
    private static function invalid(string $field, string $key): ApiException
    {
        return new ApiException('validation_failed', 422, [$field => [__("errors.{$key}", [], 'ar')]]);
    }
}

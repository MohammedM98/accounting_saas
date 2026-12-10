<?php

namespace App\Modules\Platform\Queries;

use App\Modules\Core\Enums\TenantStatus;
use App\Modules\Core\Models\Tenant;
use App\Modules\Platform\Enums\BillingCycle;
use App\Modules\Platform\Enums\SubscriptionStatus;
use App\Modules\Platform\Models\Subscription;
use App\Support\Money;
use App\Support\TenantBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What GET /api/v1/platform/dashboard shows the platform owner (S5-04). Reads tenants, subscriptions
 * and plans only, never a company's books (screens S5 section 1.2), as no company (forPlatform). The
 * counts by state follow V-33's rule (CurrentSubscription::readOnly): a trial or a paid period past its
 * end counts as expired before the hourly job runs, and a company with no current row as expired. mrr
 * is per plan currency over the current active rows not past their end, at today's prices: the monthly
 * prices summed, plus the yearly prices summed and divided by 12 once (lookahead Q-10-11). Months and
 * day windows are the platform's, in UTC (it has no time zone of its own).
 */
final class PlatformDashboardQuery
{
    public const TRIALS_WITHIN_DAYS = 7;

    public const RENEWALS_WITHIN_DAYS = 30;

    public const LIST_LIMIT = 10;

    /** V-33's end of an active row (CurrentSubscription::end): the period's, else the trial's; none never ends. */
    private const ACTIVE_NOT_ENDED = '(coalesce(current_period_ends_at, trial_ends_at) is null or coalesce(current_period_ends_at, trial_ends_at) > ?)';

    /**
     * @return array{
     *     figures: array{companies_total: array{value: int, previous: int, change: string|null}, trial_count: int, active_count: int, inactive_count: int, blocked_count: int},
     *     mrr: list<array{currency_code: string, amount: string}>,
     *     new_by_month: list<array{month: string, count: int}>,
     *     by_status: list<array{status: string, count: int}>,
     *     trials_ending: Collection<int, Subscription>,
     *     renewals_due: Collection<int, Subscription>,
     * }
     */
    public function run(): array
    {
        $now = Carbon::now();
        $tenants = Tenant::query()->selectRaw('count(*) as total, count(case when created_at < ? then 1 end) as previous, '
            .'count(case when status = ? then 1 end) as blocked', [$now->copy()->startOfMonth(), TenantStatus::Suspended->value])
            ->firstOrFail();
        $companies = (int) $tenants->getAttribute('total');
        $previous = (int) $tenants->getAttribute('previous');

        $states = array_fill_keys(array_map(fn (SubscriptionStatus $s) => $s->value, SubscriptionStatus::cases()), 0);
        $byState = $this->current()->selectRaw('case '
            ."when status = 'trial' and (trial_ends_at is null or trial_ends_at > ?) then 'trial' "
            ."when status = 'active' and ".self::ACTIVE_NOT_ENDED." then 'active' "
            ."when status = 'suspended' then 'suspended' else 'expired' end as state, count(*) as n", [$now, $now])
            ->groupBy('state')->pluck('n', 'state');
        foreach ($byState as $state => $n) {
            $states[$state] = (int) $n;
        }
        // A company with no current row is read-only (V-33 fails closed): it counts as expired.
        $states['expired'] = $companies - $states['trial'] - $states['active'] - $states['suspended'];

        return [
            'figures' => [
                'companies_total' => ['value' => $companies, 'previous' => $previous, 'change' => self::change($companies, $previous)],
                'trial_count' => $states['trial'],
                'active_count' => $states['active'],
                'inactive_count' => $states['expired'] + $states['suspended'],
                'blocked_count' => (int) $tenants->getAttribute('blocked'),
            ],
            'mrr' => $this->mrr($now),
            'new_by_month' => $this->newByMonth($now),
            'by_status' => array_map(fn (string $s) => ['status' => $s, 'count' => $states[$s]], array_keys($states)),
            'trials_ending' => $this->current()->with(['tenant:id,name', 'plan:id,name_ar'])->where('status', SubscriptionStatus::Trial)
                ->where('trial_ends_at', '>', $now)->where('trial_ends_at', '<=', $now->copy()->addDays(self::TRIALS_WITHIN_DAYS))
                ->orderBy('trial_ends_at')->orderBy('id')->limit(self::LIST_LIMIT)->get(),
            'renewals_due' => $this->current()->with(['tenant:id,name', 'plan:id,name_ar'])->where('status', SubscriptionStatus::Active)
                ->where('current_period_ends_at', '>', $now)->where('current_period_ends_at', '<=', $now->copy()->addDays(self::RENEWALS_WITHIN_DAYS))
                ->orderBy('current_period_ends_at')->orderBy('id')->limit(self::LIST_LIMIT)->get(),
        ];
    }

    /** @return TenantBuilder<Subscription> every company's current row */
    private function current(): TenantBuilder
    {
        return Subscription::forPlatform()->where('is_current', true);
    }

    /** @return list<array{currency_code: string, amount: string}> by currency code */
    private function mrr(Carbon $now): array
    {
        $groups = $this->current()->where('status', SubscriptionStatus::Active)
            ->whereRaw(self::ACTIVE_NOT_ENDED, [$now])
            ->selectRaw('plan_id, billing_cycle, count(*) as n')->groupBy('plan_id', 'billing_cycle')->with('plan')->get();

        $monthly = $yearly = [];
        foreach ($groups as $group) {
            $plan = $group->plan;
            $currency = $plan->currency_code;
            $monthly[$currency] ??= '0';
            $yearly[$currency] ??= '0';
            $count = (string) $group->getAttribute('n');
            if ($group->billing_cycle === BillingCycle::Yearly) {
                $yearly[$currency] = Money::add($yearly[$currency], Money::mul($plan->price_yearly, $count));
            } else {
                $monthly[$currency] = Money::add($monthly[$currency], Money::mul($plan->price_monthly, $count));
            }
        }
        ksort($monthly);

        return array_map(fn (string $currency) => ['currency_code' => $currency,
            'amount' => Money::add($monthly[$currency], Money::div($yearly[$currency], '12'))], array_keys($monthly));
    }

    /** @return list<array{month: string, count: int}> the last 12 months, this one last, each with its count */
    private function newByMonth(Carbon $now): array
    {
        $from = $now->copy()->startOfMonth()->subMonthsNoOverflow(11);
        $counts = Tenant::query()->where('created_at', '>=', $from)
            ->selectRaw("date_format(created_at, '%Y-%m') as month, count(*) as n")->groupBy('month')->pluck('n', 'month');

        $months = [];
        for ($month = $from->copy(); $month->lessThanOrEqualTo($now); $month->addMonthNoOverflow()) {
            $months[] = ['month' => $month->format('Y-m'), 'count' => (int) ($counts[$month->format('Y-m')] ?? 0)];
        }

        return $months;
    }

    /** (value − previous) / previous × 100, two decimals; null when previous is zero (screens S3 section 1.1). */
    private static function change(int $value, int $previous): ?string
    {
        // Rounded to 2 places, Money still prints 4: the last two are zeros.
        return $previous === 0 ? null
            : substr(Money::div(Money::mul(Money::sub((string) $value, (string) $previous), '100'), (string) $previous, 2), 0, -2);
    }
}

<?php

namespace App\Modules\Platform\Queries;

use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Platform\Models\Plan;
use App\Modules\Platform\Services\CurrentSubscription;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The companies of S5-05 (GET /api/v1/platform/companies and its export), read as no company: tenants,
 * each company's current subscription row and plan, and its users (the owner, the active count and the
 * latest sign-in) only, never its books (screens S5 section 1.2). Two queries a page: the strip's
 * counts over the filters (its total pages the list), then the page with every row's counts from one
 * grouped read of users, never one per row. The state of a company is V-33's rule, as the dashboard
 * counts it: a trial or a paid period past its end is expired before the hourly job runs, and a company
 * with no current row is expired. Moments are UTC (decision 110).
 */
final class CompanyList
{
    public const MAX_EXPORT = 10000;

    /**
     * V-33's state of the current row s, as the dashboard counts it; no current row is expired. Two bindings: now, now.
     *
     * @return literal-string
     */
    private static function state(): string
    {
        return "(case when s.id is null then 'expired' else ".CurrentSubscription::stateSql('s.').' end)';
    }

    /** S5-05's ends_at: the trial's end during a trial, else the paid period's (CurrentSubscription::end). */
    private const ENDS_AT = "(case when s.status = 'trial' then s.trial_ends_at else coalesce(s.current_period_ends_at, s.trial_ends_at) end)";

    /**
     * One page and the strip.
     *
     * @param  array{sort: string, page: int, per_page: int, search?: string, subscription_status?: string, plan_id?: int, status?: string, ends_within?: int, ids?: list<int>}  $filters
     * @return array{rows: Collection<int, Tenant>, stats: array{total: int, trial_count: int, active_count: int, inactive_count: int}}
     */
    public function page(array $filters): array
    {
        $now = Carbon::now();
        $stats = $this->stats($filters, $now);
        $rows = $stats['total'] === 0 ? new Collection : $this->rows($filters, $now)
            ->forPage($filters['page'], $filters['per_page'])->get();

        return ['rows' => $rows, 'stats' => $stats];
    }

    /**
     * Every row of the filters, in the list's order, as the cells of the Excel file (S5-05's columns,
     * lang/ar/export.php): dates (UTC) as yyyy-mm-dd, the last sign-in to the minute. More than
     * MAX_EXPORT rows is refused.
     *
     * @param  array{sort: string, page?: int, per_page?: int, search?: string, subscription_status?: string, plan_id?: int, status?: string, ends_within?: int, ids?: list<int>}  $filters
     * @return list<list<string>>
     */
    public function export(array $filters): array
    {
        $now = Carbon::now();
        if ($this->filtered($filters, $now)->count() > self::MAX_EXPORT) {
            throw ValidationException::withMessages(['filter' => __('export.platform_companies.too_many', ['max' => self::MAX_EXPORT], 'ar')]);
        }
        $text = fn (string $key) => (string) __("export.platform_companies.{$key}");
        // A joined moment is stored as yyyy-mm-dd hh:mm:ss (UTC): its first 10 or 16 characters.
        $moment = fn (mixed $value, int $length) => $value === null ? '' : substr((string) $value, 0, $length);

        return array_values($this->rows($filters, $now)->get()->map(fn (Tenant $row) => [
            $row->name,
            (string) $row->legal_name,
            (string) $row->tax_number,
            (string) $row->getAttribute('owner_name'),
            (string) $row->getAttribute('owner_email'),
            (string) $row->created_at?->format('Y-m-d'),
            (string) $row->getAttribute('plan_name_ar'),
            $text('subscription_statuses.'.$row->getAttribute('subscription_state')),
            $moment($row->getAttribute('ends_at'), 10),
            $text("statuses.{$row->status->value}"),
            (string) (int) $row->getAttribute('users_count'),
            $moment($row->getAttribute('last_login_at'), 16),
        ])->all());
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{total: int, trial_count: int, active_count: int, inactive_count: int}
     */
    private function stats(array $filters, Carbon $now): array
    {
        $counts = $this->filtered($filters, $now)->selectRaw('count(*) as total, '
            .'count(case when '.self::state()." = 'trial' then 1 end) as trial_count, "
            .'count(case when '.self::state()." = 'active' then 1 end) as active_count, "
            .'count(case when '.self::state()." in ('expired', 'suspended') then 1 end) as inactive_count", [$now, $now, $now, $now, $now, $now])
            ->firstOrFail();

        return array_map(fn (string $key) => (int) $counts->getAttribute($key),
            ['total' => 'total', 'trial_count' => 'trial_count', 'active_count' => 'active_count', 'inactive_count' => 'inactive_count']);
    }

    /**
     * The filtered companies in the list's order, with the columns PlatformCompanyResource reads.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<Tenant>
     */
    private function rows(array $filters, Carbon $now): Builder
    {
        // Each company's users in one grouped read: active ones (V-32), the latest sign-in, the first owner.
        $users = User::forPlatform()->selectRaw('tenant_id, count(case when is_active = 1 then 1 end) as users_count, '
            .'max(last_login_at) as last_login_at, min(case when is_owner = 1 then id end) as owner_id')->groupBy('tenant_id');
        $plan = fn (string $column) => Plan::query()->select($column)->whereColumn('plans.id', 's.plan_id');

        $query = $this->filtered($filters, $now)
            ->leftJoinSub($users, 'u', 'u.tenant_id', '=', 'tenants.id')
            ->leftJoin('users as o', fn (JoinClause $join) => $join->on('o.tenant_id', '=', 'tenants.id')->on('o.id', '=', 'u.owner_id'))
            ->select('tenants.*', 's.id as subscription_id', 's.plan_id', 's.billing_cycle', 's.trial_ends_at', 's.current_period_ends_at',
                'u.users_count', 'u.last_login_at', 'o.id as owner_id', 'o.name as owner_name', 'o.email as owner_email')
            ->selectRaw(self::state().' as subscription_state, '.self::ENDS_AT.' as ends_at', [$now, $now])
            ->addSelect(['plan_code' => $plan('code'), 'plan_name_ar' => $plan('name_ar')]);

        $sort = ltrim($filters['sort'], '-');
        $column = ['created_at' => 'tenants.created_at', 'name' => 'tenants.name', 'ends_at' => 'ends_at', 'last_login_at' => 'u.last_login_at'][$sort];

        // A company with no end or no sign-in comes last either way (MySQL puts NULL first ascending).
        return $query->orderByRaw("{$column} is null")->orderBy($column, str_starts_with($filters['sort'], '-') ? 'desc' : 'asc')
            ->orderByDesc('tenants.created_at')->orderByDesc('tenants.id');
    }

    /**
     * The companies joined to their current row (s), with S5-05's search and filters.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<Tenant>
     */
    private function filtered(array $filters, Carbon $now): Builder
    {
        $query = Tenant::query()->leftJoin('subscriptions as s',
            fn (JoinClause $join) => $join->on('s.tenant_id', '=', 'tenants.id')->where('s.is_current', true));

        if (isset($filters['search'])) {
            $like = '%'.addcslashes((string) $filters['search'], '\\%_').'%';
            $query->where(fn (Builder $q) => $q->where('tenants.name', 'like', $like)->orWhere('tenants.legal_name', 'like', $like)
                ->orWhere('tenants.tax_number', 'like', $like)
                ->orWhereIn('tenants.id', User::forPlatform()->select('tenant_id')->where('is_owner', true)->where('email', 'like', $like)));
        }
        if (isset($filters['subscription_status'])) {
            $query->whereRaw(self::state().' = ?', [$now, $now, $filters['subscription_status']]);
        }
        if (isset($filters['plan_id'])) {
            $query->where('s.plan_id', $filters['plan_id']);
        }
        if (isset($filters['status'])) {
            $query->where('tenants.status', $filters['status']);
        }
        if (isset($filters['ends_within'])) {
            $query->whereRaw(self::ENDS_AT.' > ? and '.self::ENDS_AT.' <= ?', [$now, $now->copy()->addDays((int) $filters['ends_within'])]);
        }
        if (isset($filters['ids'])) {
            $query->whereIn('tenants.id', $filters['ids']);
        }

        return $query;
    }
}

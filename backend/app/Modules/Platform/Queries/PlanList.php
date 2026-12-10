<?php

namespace App\Modules\Platform\Queries;

use App\Modules\Platform\Models\Plan;
use App\Modules\Platform\Models\Subscription;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The plans of S5-07 (GET /api/v1/platform/plans), with subscriptions_count: the companies whose
 * current row is on the plan, from one subquery. Reads plans and subscriptions only (S5 section 1.2).
 */
final class PlanList
{
    public const SORTS = ['price_monthly', 'name_ar'];

    /**
     * One page and the total.
     *
     * @param  array{sort: string, page: int, per_page: int, is_active?: bool}  $filters
     * @return array{rows: Collection<int, Plan>, total: int}
     */
    public function page(array $filters): array
    {
        $query = self::query()->when(isset($filters['is_active']), fn (Builder $q) => $q->where('is_active', $filters['is_active'] ?? true));
        $total = (clone $query)->count();
        $sort = ltrim($filters['sort'], '-');
        $rows = $total === 0 ? new Collection : $query->orderBy($sort, str_starts_with($filters['sort'], '-') ? 'desc' : 'asc')
            ->orderBy('id')->forPage($filters['page'], $filters['per_page'])->get();

        return ['rows' => $rows, 'total' => $total];
    }

    /** One plan as the list shows it, after a change. */
    public function one(int $id): Plan
    {
        return self::query()->findOrFail($id);
    }

    /** @return Builder<Plan> */
    private static function query(): Builder
    {
        return Plan::query()->select('plans.*')->addSelect(['subscriptions_count' => Subscription::forPlatform()->selectRaw('count(*)')
            ->whereColumn('subscriptions.plan_id', 'plans.id')->where('is_current', true)]);
    }
}

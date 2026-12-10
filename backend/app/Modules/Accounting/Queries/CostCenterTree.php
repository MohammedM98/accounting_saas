<?php

namespace App\Modules\Accounting\Queries;

use App\Modules\Accounting\Models\CostCenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The cost centers as S2-08 and the cost-center pickers read them (docs/packages/PK-05.md section 1),
 * like AccountTree: one level per call with filter[parent_id] (screens S2, point 2), or a flat page
 * of search hits at any level, each with its path. children_count is a subquery of the page's query
 * and the paths come from AccountTree::addPaths.
 */
final class CostCenterTree
{
    /**
     * A page of centers, each with children_count, and with path on a search.
     *
     * @param  array<string, mixed>  $query  ListCostCentersRequest's validated parameters: page, per_page, sort, search, filter[...]
     * @return LengthAwarePaginator<int, CostCenter>
     */
    public function page(array $query): LengthAwarePaginator
    {
        $filter = (array) ($query['filter'] ?? []);
        $search = isset($query['search']) && $query['search'] !== '' ? (string) $query['search'] : null;
        $sort = (string) ($query['sort'] ?? 'code');

        $page = CostCenter::query()
            ->withCount('children')
            ->tap(fn (Builder $centers) => self::filter($centers, $filter, $search))
            ->orderBy(ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc')->orderBy('id')
            ->paginate(perPage: (int) ($query['per_page'] ?? 100), page: (int) ($query['page'] ?? 1));

        if ($search !== null) {
            AccountTree::addPaths(CostCenter::class, $page->getCollection()->all(), 'name');
        }

        return $page;
    }

    /**
     * @param  Builder<CostCenter>  $centers
     * @param  array<string, mixed>  $filter
     */
    private static function filter(Builder $centers, array $filter, ?string $search): void
    {
        if (array_key_exists('parent_id', $filter)) {
            $filter['parent_id'] === 'null' ? $centers->whereNull('parent_id') : $centers->where('parent_id', (int) $filter['parent_id']);
        }
        foreach (['is_group', 'is_active'] as $flag) {
            if (isset($filter[$flag])) {
                $centers->where($flag, $filter[$flag] === '1');
            }
        }
        if (($filter['postable'] ?? null) === '1') {
            $centers->where('is_group', false)->where('is_active', true);
        }
        if ($search !== null) {
            $like = '%'.addcslashes($search, '\\%_').'%';
            $centers->where(fn (Builder $match) => $match->where('code', 'like', $like)->orWhere('name', 'like', $like));
        }
    }
}

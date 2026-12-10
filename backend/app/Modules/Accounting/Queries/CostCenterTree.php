<?php

namespace App\Modules\Accounting\Queries;

use App\Modules\Accounting\Models\CostCenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The cost centers as S2-08 and the cost-center pickers read them (docs/packages/PK-05.md section 1),
 * like AccountTree: one level per call with filter[parent_id] (screens S2, point 2), or a flat page
 * of search hits at any level, each with its path. children_count is a subquery of the page's query
 * and the paths come from one recursive query over the page's ancestors.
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
            self::addPaths($page->getCollection()->all());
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

    /**
     * Sets path on each hit: its ancestors' names from the top, empty at the top level. One recursive
     * query reads every ancestor of the page, inside the company scope.
     *
     * @param  array<int, CostCenter>  $hits
     */
    private static function addPaths(array $hits): void
    {
        $parents = array_values(array_unique(array_filter(array_map(fn (CostCenter $hit) => $hit->parent_id, $hits))));
        $ancestors = $parents === [] ? collect() : CostCenter::query()
            ->whereRaw('cost_centers.id in (with recursive up (id, parent_id, tenant_id) as ('
                .'select id, parent_id, tenant_id from cost_centers where id in ('.implode(',', array_fill(0, count($parents), '?')).') '
                .'union select c.id, c.parent_id, c.tenant_id from cost_centers c join up on c.id = up.parent_id and c.tenant_id = up.tenant_id'
                .') select id from up)', $parents)
            ->get(['id', 'parent_id', 'name'])->keyBy('id');

        foreach ($hits as $hit) {
            $names = [];
            // A loop (the service refuses one) still ends: at most one step per ancestor read.
            for ($id = $hit->parent_id; $id !== null && isset($ancestors[$id]) && count($names) < count($ancestors); $id = $ancestors[$id]->parent_id) {
                array_unshift($names, $ancestors[$id]->name);
            }
            $hit->setAttribute('path', implode(AccountTree::PATH_SEPARATOR, $names));
        }
    }
}

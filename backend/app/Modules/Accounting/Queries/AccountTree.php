<?php

namespace App\Modules\Accounting\Queries;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Support\ControlAccounts;
use App\Modules\Trade\Models\CashAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;

/**
 * The chart of accounts as S2-01 and the account pickers read it (docs/packages/PK-04.md section 1):
 * one level per call with filter[parent_id] (screens S2, point 2), or a flat page of search hits at
 * any level, each with its path. children_count is a subquery of the page's query and the paths come
 * from one recursive query over the page's ancestors, so a page costs the same few queries whatever
 * its size.
 */
final class AccountTree
{
    public function __construct(private readonly AccountPostings $postings, private readonly ControlAccounts $control) {}

    /** The three cheque accounts no manual or opening line takes (V-13). */
    public const RESERVED = ['notes_receivable', 'cheques_under_collection', 'notes_payable'];

    /** Between the names of a search hit's path, from the top. */
    public const PATH_SEPARATOR = ' › ';

    /**
     * A page of accounts, each with children_count and its currency, with path on a search, and with
     * balance and balance_side up to $balanceDate when it is given (PK-05: one more query).
     *
     * @param  array<string, mixed>  $query  ListAccountsRequest's validated parameters: page, per_page, sort, search, filter[...]
     * @return LengthAwarePaginator<int, Account>
     */
    public function page(array $query, ?string $balanceDate = null): LengthAwarePaginator
    {
        $filter = (array) ($query['filter'] ?? []);
        $search = isset($query['search']) && $query['search'] !== '' ? (string) $query['search'] : null;
        $sort = (string) ($query['sort'] ?? 'code');

        $page = Account::query()
            ->with('currency:id,code')
            ->withCount('children')
            ->tap(fn (Builder $accounts) => $this->filter($accounts, $filter, $search))
            ->tap(fn (Builder $accounts) => self::order($accounts, $sort))
            ->paginate(perPage: (int) ($query['per_page'] ?? 100), page: (int) ($query['page'] ?? 1));

        if ($search !== null) {
            self::addPaths(Account::class, $page->getCollection()->all());
        }
        if ($balanceDate !== null) {
            $balances = $this->postings->balances($page->getCollection(), $balanceDate);
            $page->getCollection()->each(fn (Account $account) => $account->forceFill($balances[$account->id]));
        }

        return $page;
    }

    /**
     * The whole chart in tree order for the export of S2-01 (screens S2, point 2), not paged: each
     * account that the filters and the search keep, after its parent and before the next sibling,
     * siblings in the sort's order. An account the filters leave out keeps its place in the walk, so
     * its children that they keep still follow their grandparent. Two queries: the accounts kept,
     * with their currency, and the links of the whole tree.
     *
     * @param  array<string, mixed>  $query  ExportAccountsRequest's validated parameters: sort, search, filter[...]
     * @return list<Account>
     */
    public function export(array $query): array
    {
        // The level the screen loads its tree by (filter[parent_id]) never narrows the file.
        $filter = Arr::except((array) ($query['filter'] ?? []), 'parent_id');
        $search = isset($query['search']) && $query['search'] !== '' ? (string) $query['search'] : null;
        $sort = (string) ($query['sort'] ?? 'code');

        $kept = Account::query()->with('currency:id,code')
            ->tap(fn (Builder $accounts) => $this->filter($accounts, $filter, $search))->get()->keyBy('id');
        $children = [];
        foreach (Account::query()->tap(fn (Builder $accounts) => self::order($accounts, $sort))->get(['id', 'parent_id']) as $link) {
            $children[$link->parent_id ?? 0][] = $link->id;
        }

        $rows = [];
        $seen = [];
        $next = array_reverse($children[0] ?? []);
        while ($next !== []) {
            $id = array_pop($next);
            if (isset($seen[$id])) {
                continue; // a loop in the tree (V-02 refuses one) is walked once
            }
            $seen[$id] = true;
            if (isset($kept[$id])) {
                $rows[] = $kept[$id];
            }
            array_push($next, ...array_reverse($children[$id] ?? []));
        }

        return $rows;
    }

    /**
     * Siblings in the sort's order (code or name_ar, - for descending), then by id; the list and the
     * export sort alike.
     *
     * @param  Builder<Account>  $accounts
     */
    private static function order(Builder $accounts, string $sort): void
    {
        $accounts->orderBy(ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc')->orderBy('id');
    }

    /**
     * @param  Builder<Account>  $accounts
     * @param  array<string, mixed>  $filter
     */
    private function filter(Builder $accounts, array $filter, ?string $search): void
    {
        if (array_key_exists('parent_id', $filter)) {
            $filter['parent_id'] === 'null' ? $accounts->whereNull('parent_id') : $accounts->where('parent_id', (int) $filter['parent_id']);
        }
        if (isset($filter['type'])) {
            $accounts->whereIn('type', explode(',', (string) $filter['type']));
        }
        foreach (['is_group', 'is_active'] as $flag) {
            if (isset($filter[$flag])) {
                $accounts->where($flag, $filter[$flag] === '1');
            }
        }
        if (isset($filter['currency_id'])) {
            $accounts->where('currency_id', (int) $filter['currency_id']);
        }
        if (($filter['postable'] ?? null) === '1') {
            $accounts->where('is_group', false)->where('is_active', true);
        }
        if (($filter['exclude_reserved'] ?? null) === '1') {
            $this->withoutKeys($accounts, self::RESERVED);
        }
        if (($filter['exclude_control'] ?? null) === '1') {
            $accounts->whereNotIn('id', $this->control->ids()); // V-15: receivables, payables and the partners' accounts
        }
        if (($filter['exclude_cash'] ?? null) === '1') {
            $accounts->whereNotIn('id', CashAccount::query()->select('account_id')); // V-19: the ledgers of cash boxes and banks
        }
        if (($filter['exclude_system'] ?? null) === '1') {
            $accounts->whereNull('system_key'); // the invoice line pickers: no account of conventions C7 (screens S2-01)
        }
        if (isset($filter['usable_currency_id'])) {
            // V-14 (decision 104): an account open to any currency, or limited to this one.
            $accounts->where(fn (Builder $open) => $open->whereNull('currency_id')->orWhere('currency_id', (int) $filter['usable_currency_id']));
        }
        if ($search !== null) {
            $like = '%'.addcslashes($search, '\\%_').'%';
            $accounts->where(fn (Builder $match) => $match->where('code', 'like', $like)
                ->orWhere('name_ar', 'like', $like)->orWhere('name_en', 'like', $like));
        }
    }

    /**
     * @param  Builder<Account>  $accounts
     * @param  list<string>  $keys
     */
    private function withoutKeys(Builder $accounts, array $keys): void
    {
        $accounts->where(fn (Builder $kept) => $kept->whereNull('system_key')->orWhereNotIn('system_key', $keys));
    }

    /**
     * Sets path on each hit: its ancestors' names ($name: name_ar of an account, name of a cost
     * center) from the top, empty at the top level. One recursive query reads every ancestor of the
     * page, inside the company scope. Shared with CostCenterTree, a tree of the same shape.
     *
     * @param  class-string<Account|CostCenter>  $model
     * @param  array<int, Account|CostCenter>  $hits
     */
    public static function addPaths(string $model, array $hits, string $name = 'name_ar'): void
    {
        $table = $model === CostCenter::class ? 'cost_centers' : 'accounts'; // a literal, as raw SQL takes only
        $parents = array_values(array_unique(array_filter(array_map(fn (Model $hit) => $hit->getAttribute('parent_id'), $hits))));
        $ancestors = $parents === [] ? collect() : $model::query()
            ->whereRaw("{$table}.id in (with recursive up (id, parent_id, tenant_id) as ("
                ."select id, parent_id, tenant_id from {$table} where id in (".implode(',', array_fill(0, count($parents), '?')).') '
                ."union select a.id, a.parent_id, a.tenant_id from {$table} a join up on a.id = up.parent_id and a.tenant_id = up.tenant_id"
                .') select id from up)', $parents)
            ->get(['id', 'parent_id', $name])->keyBy('id');

        foreach ($hits as $hit) {
            $names = [];
            // A loop in the tree (V-02 refuses one) still ends: the query's union drops a row met twice,
            // and this walk takes at most one step per ancestor read.
            for ($id = $hit->getAttribute('parent_id'); $id !== null && isset($ancestors[$id]) && count($names) < count($ancestors); $id = $ancestors[$id]->getAttribute('parent_id')) {
                array_unshift($names, $ancestors[$id]->getAttribute($name));
            }
            $hit->setAttribute('path', implode(self::PATH_SEPARATOR, $names));
        }
    }
}

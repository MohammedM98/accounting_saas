<?php

namespace App\Modules\Trade\Queries;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Trade\Models\Partner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

/**
 * The parties as S3-01 and the partner pickers read them (docs/packages/PK-06.md section 1): one query
 * for a page, its currency and control accounts joined, filtered by kind, status, currency, the credit
 * limit, a control account and ids, searched by code, name, phone or tax number, sorted by name, code or
 * either signed balance; PartnerBalances::forPage when the balances are asked for. The Excel file of
 * S3-01 holds every row of the filters with its balances, at most MAX_EXPORT.
 */
final class PartnerList
{
    public const SORTS = ['name', 'code', 'receivable_balance', 'payable_balance'];

    /** The most rows one Excel file holds (screens S3-01, part 6). */
    public const MAX_EXPORT = 10000;

    public function __construct(private readonly PartnerBalances $balances) {}

    /**
     * @param  array<string, mixed>  $filters  ListPartnersRequest::filters()
     * @return LengthAwarePaginator<int, Partner> each row with the codes and names of its currency and accounts, and its balances when include_balance
     */
    public function page(array $filters): LengthAwarePaginator
    {
        $page = $this->query($filters)->paginate($filters['per_page'], ['*'], 'page', $filters['page']);
        if ($filters['include_balance'] ?? false) {
            $balances = $this->balances->forPage($page->items(), $filters['date'] ?? null);
            foreach ($page->items() as $partner) {
                $partner->forceFill($balances[$partner->id]);
            }
        }

        return $page;
    }

    /**
     * Every row of the filters in the list's order as the cells of S3-01's Excel file (lang/ar/export.php),
     * the balances as four-decimal text. More than MAX_EXPORT rows is refused with validation_failed on
     * filter, counted before a row is read.
     *
     * @param  array<string, mixed>  $filters
     * @return list<list<string>>
     */
    public function export(array $filters): array
    {
        $tooMany = fn () => ValidationException::withMessages(['filter' => __('export.partners.too_many', ['max' => self::MAX_EXPORT], 'ar')]);
        if (self::filtered($filters)->count() > self::MAX_EXPORT) {
            throw $tooMany();
        }
        // One row past the limit is read, so parties saved between the count and the read never make the file longer.
        $partners = $this->query($filters)->limit(self::MAX_EXPORT + 1)->get();
        if ($partners->count() > self::MAX_EXPORT) {
            throw $tooMany();
        }
        $balances = $this->balances->forPage($partners, $filters['date'] ?? null);
        $text = fn (string $key) => (string) __("export.partners.{$key}");
        $side = fn (?string $side) => $side === null ? '' : $text("sides.{$side}");

        return array_values($partners->map(function (Partner $partner) use ($balances, $text, $side): array {
            $balance = $balances[$partner->id];

            return [
                $partner->code,
                $partner->name,
                implode('، ', array_keys(array_filter([$text('customer') => $partner->is_customer, $text('supplier') => $partner->is_supplier]))),
                (string) $partner->phone,
                (string) $partner->tax_number,
                (string) ($partner->getAttribute('currency_code') ?? $text('base_currency')),
                (string) $balance['receivable_balance'],
                $side($balance['receivable_side']),
                (string) $balance['payable_balance'],
                $side($balance['payable_side']),
                $partner->is_customer ? ($partner->credit_limit ?? $text('no_limit')) : '',
                $balance['over_limit'] ? $text('over_limit') : '',
                $text($partner->is_active ? 'active' : 'inactive'),
            ];
        })->all());
    }

    /** The base currency's code, the list's meta.currency_code. */
    public function currencyCode(): string
    {
        return (string) Currency::query()->where('is_base', true)->value('code');
    }

    /**
     * The parties of the filters, unsorted, with the balances joined as `balances` when $balances or
     * the over-limit filter asks for them (PartnerBalances::joinBalances).
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<Partner>
     */
    public static function filtered(array $filters, bool $balances = false): Builder
    {
        $search = isset($filters['search']) ? '%'.addcslashes((string) $filters['search'], '\\%_').'%' : null;
        $query = Partner::query();
        if ($balances || ($filters['over_limit'] ?? false)) {
            PartnerBalances::joinBalances($query, $filters['date'] ?? null);
        }

        return $query
            ->when($filters['kind'] ?? null, fn (Builder $q, string $kind) => $q->where($kind === 'customer' ? 'partners.is_customer' : 'partners.is_supplier', true))
            ->when(isset($filters['is_active']), fn (Builder $q) => $q->where('partners.is_active', (bool) $filters['is_active']))
            ->when($filters['currency_id'] ?? null, fn (Builder $q, int $id) => $q->where('partners.currency_id', $id))
            ->when($filters['control_account_id'] ?? null, fn (Builder $q, int $id) => $q->where(fn (Builder $either) => $either
                ->where('partners.receivable_account_id', $id)->orWhere('partners.payable_account_id', $id)))
            ->when($filters['ids'] ?? null, fn (Builder $q, array $ids) => $q->whereIn('partners.id', $ids))
            ->when($filters['over_limit'] ?? false, fn (Builder $q) => $q->whereRaw(PartnerBalances::OVER_LIMIT))
            ->when($search, fn (Builder $q, string $like) => $q->where(fn (Builder $match) => $match->where('partners.code', 'like', $like)
                ->orWhere('partners.name', 'like', $like)->orWhere('partners.phone', 'like', $like)->orWhere('partners.tax_number', 'like', $like)));
    }

    /**
     * The filtered parties in the list's order, with the codes and names of their currency and accounts.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<Partner>
     */
    private function query(array $filters): Builder
    {
        $sort = (string) $filters['sort'];
        $column = ltrim($sort, '-');
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $byBalance = in_array($column, ['receivable_balance', 'payable_balance'], true);
        $balance = $column === 'receivable_balance' ? 'coalesce(balances.receivable_net, 0) ' : 'coalesce(balances.payable_net, 0) ';

        return self::filtered($filters, $byBalance)
            ->leftJoin('currencies', fn (JoinClause $join) => $join->on('currencies.id', '=', 'partners.currency_id')
                ->on('currencies.tenant_id', '=', 'partners.tenant_id'))
            ->leftJoin('accounts as receivable', fn (JoinClause $join) => $join->on('receivable.id', '=', 'partners.receivable_account_id')
                ->on('receivable.tenant_id', '=', 'partners.tenant_id'))
            ->leftJoin('accounts as payable', fn (JoinClause $join) => $join->on('payable.id', '=', 'partners.payable_account_id')
                ->on('payable.tenant_id', '=', 'partners.tenant_id'))
            ->select('partners.*', 'currencies.code as currency_code', 'receivable.code as receivable_account_code',
                'receivable.name_ar as receivable_account_name', 'payable.code as payable_account_code', 'payable.name_ar as payable_account_name')
            ->when($byBalance, fn (Builder $q) => $q->orderByRaw($balance.$direction),
                fn (Builder $q) => $q->orderBy("partners.{$column}", $direction))
            ->orderBy('partners.name')->orderBy('partners.id');
    }
}

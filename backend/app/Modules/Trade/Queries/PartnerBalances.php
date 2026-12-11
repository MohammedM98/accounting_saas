<?php

namespace App\Modules\Trade\Queries;

use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Queries\AccountPostings;
use App\Modules\Core\Models\Tenant;
use App\Modules\Trade\Models\Partner;
use App\Support\Money;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Arr;

/**
 * The base balances of the parties (docs/packages/PK-06.md section 1; screens S3-01): from the booked
 * lines (posted, reversed) that name a party on its own control accounts. receivable_balance is
 * base_debit − base_credit on receivable_account_id, payable_balance base_credit − base_debit on
 * payable_account_id, each given unsigned with its side (null when zero, both null for a party without
 * that account); over_limit when the receivable balance is above credit_limit (screens S3 point 7).
 * One grouped query for a page, never one per row.
 */
final class PartnerBalances
{
    /**
     * The signed nets of each party named by a booked line dated up to $date (the company's today when
     * null: a line dated later is not part of the balance yet): partner_id, receivable_net (debit −
     * credit) and payable_net (credit − debit), each on the party's own account only.
     *
     * @return Builder<JournalLine>
     */
    public static function nets(?string $date = null): Builder
    {
        return AccountPostings::booked()
            ->join('partners', fn (JoinClause $join) => $join->on('partners.id', '=', 'journal_lines.partner_id')
                ->on('partners.tenant_id', '=', 'journal_lines.tenant_id'))
            ->where('journal_entries.entry_date', '<=', $date ?? self::today())
            ->groupBy('journal_lines.partner_id')
            ->groupBy('journal_lines.tenant_id')
            ->selectRaw('journal_lines.tenant_id as tenant_id, journal_lines.partner_id as partner_id, '
                .'sum(case when journal_lines.account_id = partners.receivable_account_id then journal_lines.base_debit - journal_lines.base_credit else 0 end) as receivable_net, '
                .'sum(case when journal_lines.account_id = partners.payable_account_id then journal_lines.base_credit - journal_lines.base_debit else 0 end) as payable_net');
    }

    /** Today in the company's time zone, as FiscalYearService reads it: the date of the balances when none is given. */
    public static function today(): string
    {
        return CarbonImmutable::now(Tenant::query()->findOrFail(app(TenantContext::class)->id())->timezone)->toDateString();
    }

    /**
     * Left-joins nets() to a query of partners as `balances`, for a sort, a filter or the stats.
     *
     * @param  Builder<Partner>  $partners
     */
    public static function joinBalances(Builder $partners, ?string $date = null): void
    {
        $partners->leftJoinSub(self::nets($date), 'balances', fn (JoinClause $join) => $join->on('balances.partner_id', '=', 'partners.id')
            ->on('balances.tenant_id', '=', 'partners.tenant_id'));
    }

    /** The SQL of over_limit over a query joined by joinBalances(). */
    public const OVER_LIMIT = 'partners.credit_limit is not null and partners.receivable_account_id is not null '
        .'and coalesce(balances.receivable_net, 0) > partners.credit_limit';

    /**
     * @param  iterable<Partner>  $partners
     * @return array<int, array{receivable_balance: ?string, receivable_side: ?string, payable_balance: ?string, payable_side: ?string, over_limit: bool}> by party id
     */
    public function forPage(iterable $partners, ?string $date = null): array
    {
        return $this->of(array_values([...$partners]), $date);
    }

    /** @return array{receivable_balance: ?string, receivable_side: ?string, payable_balance: ?string, payable_side: ?string, over_limit: bool} */
    public function forPartner(Partner $partner, ?string $date = null): array
    {
        return $this->of([$partner], $date)[$partner->id];
    }

    /**
     * The strip of S3-01 over the list's filters except paging, sort and the status filter (screens S3
     * 1.1), each a figure with no comparison, as of today.
     *
     * @param  array<string, mixed>  $filters  PartnerList's filters
     * @return array{active_count: array<string, mixed>, receivables_total: array<string, mixed>, payables_total: array<string, mixed>, over_limit_count: array<string, mixed>}
     */
    public function stats(array $filters): array
    {
        // One aggregate row, always one, whatever the filters hold.
        $row = PartnerList::filtered(Arr::except($filters, ['is_active']), balances: true)
            ->selectRaw('count(case when partners.is_active then 1 end) as active_count, '
                .'sum(balances.receivable_net) as receivables_total, sum(balances.payable_net) as payables_total, '
                .'count(case when '.self::OVER_LIMIT.' then 1 end) as over_limit_count')->sole();
        $figure = fn (int|string $value) => ['value' => $value, 'previous' => null, 'change' => null];

        $sum = fn (string $key) => Money::add($row->getAttribute($key) ?? '0');

        return ['active_count' => $figure((int) $row->getAttribute('active_count')), 'receivables_total' => $figure($sum('receivables_total')),
            'payables_total' => $figure($sum('payables_total')), 'over_limit_count' => $figure((int) $row->getAttribute('over_limit_count'))];
    }

    /**
     * @param  list<Partner>  $partners
     * @return array<int, array{receivable_balance: ?string, receivable_side: ?string, payable_balance: ?string, payable_side: ?string, over_limit: bool}>
     */
    private function of(array $partners, ?string $date = null): array
    {
        if ($partners === []) {
            return [];
        }
        $nets = self::nets($date)->whereIn('journal_lines.partner_id', array_map(fn (Partner $p) => $p->id, $partners))
            ->get()->keyBy('partner_id');

        $balances = [];
        foreach ($partners as $partner) {
            $net = $nets->get($partner->id);
            $receivableNet = $net?->getAttribute('receivable_net') ?? '0';
            [$receivable, $receivableSide] = self::sided($partner->receivable_account_id, $receivableNet, 'debit', 'credit');
            [$payable, $payableSide] = self::sided($partner->payable_account_id, $net?->getAttribute('payable_net') ?? '0', 'credit', 'debit');
            $balances[$partner->id] = ['receivable_balance' => $receivable, 'receivable_side' => $receivableSide,
                'payable_balance' => $payable, 'payable_side' => $payableSide,
                'over_limit' => $partner->receivable_account_id !== null && $partner->credit_limit !== null
                    && Money::compare($receivableNet, $partner->credit_limit) > 0];
        }

        return $balances;
    }

    /** @return array{?string, ?string} the unsigned balance and its side; both null without the account */
    private static function sided(?int $account, mixed $net, string $positive, string $negative): array
    {
        if ($account === null) {
            return [null, null];
        }
        $sign = Money::compare($net, '0');

        return [$sign < 0 ? Money::negate($net) : Money::add($net), match ($sign) {
            1 => $positive, -1 => $negative, default => null
        }];
    }
}

<?php

namespace App\Modules\Trade\Queries;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Queries\AccountPostings;
use App\Modules\Trade\Models\CashAccount;
use App\Support\Money;
use App\Support\ReferenceGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;

/**
 * The cash boxes and banks as S3-04 and the cash-account pickers read them (docs/packages/PK-06.md
 * section 1): filtered by type, currency, branch and status, searched by name, bank name or account
 * number, boxes first then by name, by name, or by balance. balance (cash-accounts.manage only) is
 * debit − credit of the booked lines on the ledger account in its currency, dated up to today; in_use
 * is a row ReferenceGuard finds or a booked line on the ledger (section 7 point 6). One grouped query
 * a page for the balances and one for the ledgers in use; the strip in base currency, as of today.
 */
final class CashAccountList
{
    public const SORTS = ['type', 'name', 'balance'];

    public function __construct(private readonly ReferenceGuard $references) {}

    /**
     * @param  array<string, mixed>  $filters  ListCashAccountsRequest::filters()
     * @return LengthAwarePaginator<int, CashAccount> each row with in_use, and balance when include_balance
     */
    public function page(array $filters): LengthAwarePaginator
    {
        $sort = (string) $filters['sort'];
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $query = self::filtered($filters)->select('cash_accounts.*')->with(['account:id,code,name_ar', 'currency:id,code,decimal_places', 'branch:id,name']);
        match (ltrim($sort, '-')) {
            'name' => $query->orderBy('cash_accounts.name', $direction),
            'balance' => $query->leftJoinSub(self::nets((string) $filters['date'])->whereIn('journal_lines.account_id', self::ledgers()), 'nets', fn (JoinClause $join) => $join
                ->on('nets.account_id', '=', 'cash_accounts.account_id')->on('nets.tenant_id', '=', 'cash_accounts.tenant_id'))
                ->orderByRaw("coalesce(nets.balance, 0) {$direction}"),
            default => $query->orderByRaw("case when cash_accounts.type = 'cash' then 0 else 1 end {$direction}"), // type
        };
        $page = $query->orderBy('cash_accounts.name')->orderBy('cash_accounts.id')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page']);
        $this->decorate($page->items(), $filters['include_balance'] ? (string) $filters['date'] : null);

        return $page;
    }

    /**
     * Sets in_use on each of $boxes, and balance (four-decimal text in the box's currency) when $date is given.
     *
     * @param  array<int, CashAccount>  $boxes
     */
    public function decorate(array $boxes, ?string $date): void
    {
        if ($boxes === []) {
            return;
        }
        $ledgers = array_map(fn (CashAccount $box) => $box->account_id, $boxes);
        $used = array_flip($this->references->usedKeys($boxes));
        $booked = array_flip(AccountPostings::booked()->whereIn('journal_lines.account_id', $ledgers)
            ->distinct()->pluck('journal_lines.account_id')->map(fn ($id) => (int) $id)->all());
        $balances = $date === null ? [] : self::nets($date)->whereIn('journal_lines.account_id', $ledgers)->pluck('balance', 'account_id')->all();
        foreach ($boxes as $box) {
            $box->setAttribute('in_use', isset($used[$box->id]) || isset($booked[$box->account_id]));
            if ($date !== null) {
                $box->setAttribute('balance', Money::add($balances[$box->account_id] ?? '0'));
            }
        }
    }

    /** Whether a row points at $box or a booked line sits on its ledger (the resource of a write). */
    public function isUsed(CashAccount $box): bool
    {
        $this->decorate([$box], null);

        return (bool) $box->getAttribute('in_use');
    }

    /**
     * The strip of S3-04 over the list's filters except paging, sort and the status filter, each a
     * figure with no comparison, as of $filters['date']: the base balances of the boxes' and the banks'
     * ledgers, and of the cheques in hand (notes_receivable).
     *
     * @param  array<string, mixed>  $filters
     * @return array{cash_total: array<string, mixed>, bank_total: array<string, mixed>, cheques_in_hand_total: array<string, mixed>}
     */
    public function stats(array $filters): array
    {
        $date = (string) $filters['date'];
        $row = self::filtered(Arr::except($filters, ['is_active']))
            ->leftJoinSub(self::nets($date)->whereIn('journal_lines.account_id', self::ledgers()), 'nets', fn (JoinClause $join) => $join->on('nets.account_id', '=', 'cash_accounts.account_id')
                ->on('nets.tenant_id', '=', 'cash_accounts.tenant_id'))
            ->selectRaw("sum(case when cash_accounts.type = 'cash' then nets.base_balance end) as cash_total, "
                ."sum(case when cash_accounts.type = 'bank' then nets.base_balance end) as bank_total")
            ->sole();
        $cheques = self::nets($date)->whereIn('journal_lines.account_id', Account::query()->where('system_key', 'notes_receivable')->select('id'))
            ->value('base_balance');
        $figure = fn (mixed $value) => ['value' => Money::add($value ?? '0'), 'previous' => null, 'change' => null];

        return ['cash_total' => $figure($row->getAttribute('cash_total')), 'bank_total' => $figure($row->getAttribute('bank_total')),
            'cheques_in_hand_total' => $figure($cheques)];
    }

    /** The base currency's code, the list's meta.currency_code. */
    public function currencyCode(): string
    {
        return (string) Currency::query()->where('is_base', true)->value('code');
    }

    /** @return Builder<CashAccount> the ledgers of the company's cash accounts, so a join of nets() sums no other account */
    private static function ledgers(): Builder
    {
        return CashAccount::query()->select('account_id');
    }

    /**
     * The booked lines dated up to $date grouped by account: account_id, balance (debit − credit, in the
     * line's currency, which is the ledger's) and base_balance.
     *
     * @return Builder<JournalLine>
     */
    private static function nets(string $date): Builder
    {
        return AccountPostings::booked()->where('journal_entries.entry_date', '<=', $date)
            ->groupBy('journal_lines.tenant_id', 'journal_lines.account_id')
            ->selectRaw('journal_lines.tenant_id as tenant_id, journal_lines.account_id as account_id, '
                .'sum(journal_lines.debit) - sum(journal_lines.credit) as balance, sum(journal_lines.base_debit) - sum(journal_lines.base_credit) as base_balance');
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<CashAccount>
     */
    private static function filtered(array $filters): Builder
    {
        $search = isset($filters['search']) ? '%'.addcslashes((string) $filters['search'], '\\%_').'%' : null;

        return CashAccount::query()
            ->when($filters['type'] ?? null, fn (Builder $q, string $type) => $q->where('cash_accounts.type', $type))
            ->when($filters['currency_id'] ?? null, fn (Builder $q, int $id) => $q->where('cash_accounts.currency_id', $id))
            ->when($filters['branch_id'] ?? null, fn (Builder $q, int $id) => $q->where('cash_accounts.branch_id', $id))
            ->when(isset($filters['is_active']), fn (Builder $q) => $q->where('cash_accounts.is_active', (bool) $filters['is_active']))
            ->when($search, fn (Builder $q, string $like) => $q->where(fn (Builder $match) => $match->where('cash_accounts.name', 'like', $like)
                ->orWhere('cash_accounts.bank_name', 'like', $like)->orWhere('cash_accounts.account_number', 'like', $like)));
    }
}

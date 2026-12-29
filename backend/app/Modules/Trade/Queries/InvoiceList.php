<?php

namespace App\Modules\Trade\Queries;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Trade\Enums\InvoiceStatus;
use App\Modules\Trade\Enums\InvoiceType;
use App\Modules\Trade\Models\Invoice;
use App\Support\InvalidAmount;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\LazyCollection;
use Illuminate\Validation\ValidationException;

/**
 * The invoices and returns of one type as S3-05, S3-07 and S3-10 read them (docs/packages/PK-07.md section 1): one query
 * for a page with every name it shows joined, one for the strip and the base currency. The open balance, overdue and
 * the base amounts are calculated, never stored: total − paid − returned of a booked sales or purchase invoice, in base
 * at the invoice's own rate; $filters['date'] is the company's today. A draft counts in no figure. The Excel file holds
 * every row of the filters, at most MAX_EXPORT.
 */
final class InvoiceList
{
    /** The sortable columns, each also descending with '-'. */
    public const SORTS = ['invoice_date', 'number', 'due_date', 'total', 'base_total', 'open_balance', 'partner_name'];

    /** The invoice's own columns a row reads. */
    private const COLUMNS = ['id', 'tenant_id', 'branch_id', 'type', 'number', 'status', 'partner_id', 'invoice_date', 'due_date', 'currency_id',
        'exchange_rate', 'original_invoice_id', 'reference', 'total', 'paid_amount', 'returned_total', 'base_total', 'created_by', 'approved_at'];

    /** The most rows one Excel file holds (screens S3-05, part 6). */
    public const MAX_EXPORT = 10000;

    /** MySQL's first date. */
    private const FIRST_DATE = '1000-01-01';

    /** The days ahead of «المستحق خلال 7 أيام» (screens S3-07). */
    private const DUE_SOON_DAYS = 7;

    /** Invoice::openBalance() in SQL: null on a draft and on a return. */
    private const OPEN = "case when invoices.status <> 'draft' and invoices.type in ('sales', 'purchase') "
        .'then invoices.total - invoices.paid_amount - invoices.returned_total end';

    /** An invoice still to settle: approved or partly paid, with an open balance above zero. */
    private const UNSETTLED = "invoices.status in ('approved', 'partially_paid') and (".self::OPEN.') > 0';

    /** Invoice::isOverdue() in SQL, for the company's today. */
    private const OVERDUE = self::UNSETTLED.' and coalesce(invoices.due_date, invoices.invoice_date) < ?';

    /** Amounts in the base currency, at the invoice's own rate and rounded to the base currency's places. */
    private const COLLECTED = 'cast(round(invoices.paid_amount * invoices.exchange_rate, base.decimal_places) as decimal(18, 4))';

    private const BASE_OPEN = 'cast(round(('.self::OPEN.') * invoices.exchange_rate, base.decimal_places) as decimal(18, 4))';

    /** A booked invoice of the asked range, and of the comparison range before it. */
    private const NOW = "invoices.status <> 'draft' and invoices.invoice_date >= ?";

    private const BEFORE = "invoices.status <> 'draft' and invoices.invoice_date < ?";

    /**
     * @param  array<string, mixed>  $filters  ListInvoicesRequest::filters()
     * @return LengthAwarePaginator<int, Invoice> each row with the names InvoiceListResource reads
     */
    public function page(array $filters): LengthAwarePaginator
    {
        $page = $this->query($filters)->paginate($filters['per_page'], ['*'], 'page', $filters['page']);
        foreach ($page->items() as $invoice) {
            $invoice->setAttribute('today', $filters['date']);
        }

        return $page;
    }

    /**
     * The list's meta: the base currency's code and the strip of the type (screens S3 section 1.1) over the filters except
     * paging, sort and status. A figure over the range has the same figure over the comparison range before it (decision
     * 106), when both dates are given; one as of today has none.
     *
     * @param  array<string, mixed>  $filters
     * @return array{currency_code: string, stats: array<string, array{value: int|string, previous: int|string|null, change: string|null}>}
     */
    public function stats(array $filters): array
    {
        [$from, $to] = [$filters['date_from'] ?? null, $filters['date_to'] ?? null];
        $before = $from === null || $to === null ? null : self::before((string) $from, (string) $to);
        $from ??= self::FIRST_DATE; // every invoice is of the asked range
        $today = (string) $filters['date'];
        $soon = CarbonImmutable::parse($today)->addDays(self::DUE_SOON_DAYS)->toDateString();

        // Both ranges in one read, told apart by the first day of the asked one.
        $row = self::filtered([...Arr::except($filters, ['status']), 'date_from' => $before ?? $from])
            ->selectSub(Currency::query()->where('is_base', true)->select('code'), 'base_code')
            ->selectRaw('count(case when '.self::NOW.' then 1 end) as count, count(case when '.self::BEFORE.' then 1 end) as count_before', [$from, $from])
            ->selectRaw('sum(case when '.self::NOW.' then invoices.base_total end) as invoiced', [$from])
            ->selectRaw('sum(case when '.self::BEFORE.' then invoices.base_total end) as invoiced_before', [$from])
            ->selectRaw('sum(case when '.self::NOW.' then '.self::COLLECTED.' end) as collected', [$from])
            ->selectRaw('sum(case when '.self::BEFORE.' then '.self::COLLECTED.' end) as collected_before', [$from])
            ->selectRaw('sum(case when '.self::NOW.' and '.self::OVERDUE.' then '.self::BASE_OPEN.' end) as overdue', [$from, $today])
            ->selectRaw('count(case when '.self::NOW.' and '.self::OVERDUE.' then 1 end) as overdue_count', [$from, $today])
            ->selectRaw('sum(case when '.self::NOW.' and '.self::UNSETTLED.' and invoices.due_date between ? and ? then '.self::BASE_OPEN.' end) as due_soon',
                [$from, $today, $soon])
            ->sole();

        $count = fn (string $key) => (int) $row->getAttribute($key);
        $sum = fn (string $key) => Money::format((string) ($row->getAttribute($key) ?? '0'));
        $compared = fn (callable $read, string $key) => self::figure($read($key), $before === null ? null : $read("{$key}_before"));

        return ['currency_code' => (string) $row->getAttribute('base_code'), 'stats' => ['count' => $compared($count, 'count')] + match (InvoiceType::from((string) $filters['type'])) {
            InvoiceType::Sales => ['invoiced' => $compared($sum, 'invoiced'), 'collected' => $compared($sum, 'collected'),
                'overdue' => self::figure($sum('overdue')), 'overdue_count' => self::figure($count('overdue_count'))],
            InvoiceType::Purchase => ['invoiced' => $compared($sum, 'invoiced'), 'collected' => $compared($sum, 'collected'),
                'due_soon' => self::figure($sum('due_soon'))],
            default => ['returned' => $compared($sum, 'invoiced')],
        }];
    }

    /**
     * Every row of the filters in the list's order as the cells of its type's Excel file (lang/ar/export.php, the columns
     * named as on the screen): a draft reads «مسودة» for its number and «—» for its base total and open balance. More than
     * MAX_EXPORT rows is refused with validation_failed on filter, counted before a row is read; the rows are read one at a time.
     *
     * @param  array<string, mixed>  $filters
     * @return LazyCollection<int, list<string>>
     */
    public function export(array $filters): LazyCollection
    {
        $tooMany = fn () => ValidationException::withMessages(['filter' => __('export.invoices.too_many', ['max' => self::MAX_EXPORT], 'ar')]);
        if (self::filtered($filters)->count() > self::MAX_EXPORT) {
            throw $tooMany();
        }
        /** @var list<string> $columns */
        $columns = array_keys((array) __("export.invoices.headers.{$filters['type']}", [], 'ar'));
        $text = fn (string $key) => (string) __("export.invoices.{$key}", [], 'ar');

        // One row past the limit is read, so invoices saved between the count and the read never make the file longer.
        return $this->query($filters)->limit(self::MAX_EXPORT + 1)->cursor()->map(function (Invoice $invoice, int $index) use ($columns, $text, $filters, $tooMany): array {
            if ($index >= self::MAX_EXPORT) {
                throw $tooMany();
            }
            $draft = $invoice->status === InvoiceStatus::Draft;

            return array_map(fn (string $column) => (string) match ($column) {
                'number' => $draft ? $text('statuses.draft') : $invoice->number,
                'invoice_date' => $invoice->invoice_date->toDateString(),
                'due_date' => $invoice->due_date?->toDateString(),
                'base_total' => $draft ? '—' : $invoice->base_total,
                'open_balance' => $invoice->openBalance() ?? '—',
                'status' => $text("statuses.{$invoice->status->value}"),
                'is_overdue' => $invoice->isOverdue((string) $filters['date']) ? $text('overdue') : '',
                default => $invoice->getAttribute($column), // stored text, or a joined name
            }, $columns);
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Invoice> the filtered invoices in the list's order, with the names and codes a row shows
     */
    private function query(array $filters): Builder
    {
        $query = self::filtered($filters)
            ->leftJoin('branches', fn (JoinClause $join) => $join->on('branches.id', '=', 'invoices.branch_id')->on('branches.tenant_id', '=', 'invoices.tenant_id'))
            ->leftJoin('users', fn (JoinClause $join) => $join->on('users.id', '=', 'invoices.created_by')->on('users.tenant_id', '=', 'invoices.tenant_id'))
            // Without the notes, which no row shows and a file of 10,000 would hold in memory.
            ->select(array_map(fn (string $column) => "invoices.{$column}", self::COLUMNS))
            ->addSelect('partners.code as partner_code', 'partners.name as partner_name', 'currencies.code as currency_code',
                'currencies.decimal_places as currency_places', 'base.decimal_places as base_places', 'originals.number as original_number',
                'branches.name as branch_name', 'users.name as creator_name');

        $sort = $filters['sort'] ?? null;
        if ($sort === null && ($filters['open'] ?? false)) {
            // For the allocations and the aging: what fell due first.
            return $query->orderByRaw('coalesce(invoices.due_date, invoices.invoice_date)')->orderBy('invoices.invoice_date')->orderBy('invoices.id');
        }
        $sort = (string) ($sort ?? '-invoice_date');
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        match ($column = ltrim($sort, '-')) {
            'open_balance' => $query->orderByRaw(self::OPEN." {$direction}"),
            'partner_name' => $query->orderBy('partners.name', $direction),
            default => $query->orderBy("invoices.{$column}", $direction),
        };

        // Ties fall to the number, then the id, so a page never repeats or skips a row.
        return $query->orderBy('invoices.number', $direction)->orderBy('invoices.id', $direction);
    }

    /**
     * The invoices of the filters, unsorted, with the party, the currency, the base currency and a return's original joined.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<Invoice>
     */
    private static function filtered(array $filters): Builder
    {
        $search = isset($filters['search']) ? '%'.addcslashes((string) $filters['search'], '\\%_').'%' : null;

        return Invoice::query()
            ->join('partners', fn (JoinClause $join) => $join->on('partners.id', '=', 'invoices.partner_id')->on('partners.tenant_id', '=', 'invoices.tenant_id'))
            ->join('currencies', fn (JoinClause $join) => $join->on('currencies.id', '=', 'invoices.currency_id')->on('currencies.tenant_id', '=', 'invoices.tenant_id'))
            ->join('currencies as base', fn (JoinClause $join) => $join->on('base.tenant_id', '=', 'invoices.tenant_id')->where('base.is_base', true))
            ->leftJoin('invoices as originals', fn (JoinClause $join) => $join->on('originals.id', '=', 'invoices.original_invoice_id')
                ->on('originals.tenant_id', '=', 'invoices.tenant_id'))
            ->where('invoices.type', $filters['type'])
            ->when($filters['status'] ?? null, fn (Builder $q, array $statuses) => $q->whereIn('invoices.status', $statuses))
            ->when($filters['partner_id'] ?? null, fn (Builder $q, int $id) => $q->where('invoices.partner_id', $id))
            ->when($filters['branch_id'] ?? null, fn (Builder $q, int $id) => $q->where('invoices.branch_id', $id))
            ->when($filters['currency_id'] ?? null, fn (Builder $q, int $id) => $q->where('invoices.currency_id', $id))
            ->when($filters['original_invoice_id'] ?? null, fn (Builder $q, int $id) => $q->where('invoices.original_invoice_id', $id))
            ->when($filters['date_from'] ?? null, fn (Builder $q, string $date) => $q->where('invoices.invoice_date', '>=', $date))
            ->when($filters['date_to'] ?? null, fn (Builder $q, string $date) => $q->where('invoices.invoice_date', '<=', $date))
            ->when($filters['ids'] ?? null, fn (Builder $q, array $ids) => $q->whereIn('invoices.id', $ids))
            ->when($filters['open'] ?? false, fn (Builder $q) => $q->whereRaw(self::UNSETTLED))
            ->when($filters['overdue'] ?? false, fn (Builder $q) => $q->whereRaw(self::OVERDUE, [$filters['date']]))
            ->when($search, fn (Builder $q, string $like) => $q->where(fn (Builder $match) => $match->where('invoices.number', 'like', $like)
                ->orWhere('partners.name', 'like', $like)->orWhere('invoices.reference', 'like', $like)->orWhere('originals.number', 'like', $like)));
    }

    /**
     * The first day of the comparison range of decision 106: as many whole months before a range of whole months, else as
     * many days; it ends the day before $from. Null when it would start before MySQL's first date.
     */
    private static function before(string $from, string $to): ?string
    {
        [$first, $last] = [CarbonImmutable::parse($from), CarbonImmutable::parse($to)];
        $whole = $first->day === 1 && $last->isSameDay($last->endOfMonth());

        $before = ($whole ? $first->subMonthsNoOverflow((int) $first->diffInMonths($last->addDay()))
            : $first->subDays((int) $first->diffInDays($last->addDay())))->toDateString();

        return $before < self::FIRST_DATE ? null : $before;
    }

    /**
     * A figure of the strip; $previous null is no comparison. change is (value − previous) / |previous| × 100 to two
     * decimals (decision 106), null when previous is zero or the change
     * is past the 14 digits of an amount.
     *
     * @return array{value: int|string, previous: int|string|null, change: string|null}
     */
    private static function figure(int|string $value, int|string|null $previous = null): array
    {
        $was = (string) ($previous ?? '0');
        try {
            // Rounded to 2 places, Money still prints 4: the last two are zeros. A figure of the strip is never below zero.
            $change = Money::isZero($was) ? null : substr(Money::share(Money::sub((string) $value, $was), '100', $was, 2), 0, -2);
        } catch (InvalidAmount) {
            $change = null;
        }

        return ['value' => $value, 'previous' => $previous, 'change' => $change];
    }
}

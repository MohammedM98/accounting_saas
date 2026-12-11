<?php

namespace App\Modules\Accounting\Queries;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Core\Models\Branch;
use App\Modules\Trade\Models\Partner;
use App\Support\Money;
use App\Support\TenantContext;
use Closure;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The general ledger of S2-09 (docs/packages/PK-05.md section 1): the booked lines (entries posted or
 * reversed, never a draft) of one account, or of every account under a group, in the range, in the
 * fixed order date, number, line. The opening balance is the lines before the range under the same
 * branch and cost-center filters; each line's running balance is a window sum in that order, so a page
 * starts where the one before it ended (page_opening_balance). The partner filter keeps the lines naming the
 * party, the opening balance too (PK-06). A cost center that is a group takes the
 * centers under it, as an account group does. A page is three queries: the account with the base
 * currency's code, the figures of the range, and the page's lines.
 *
 * @phpstan-import-type LedgerLine from LedgerPage
 *
 * @phpstan-type LedgerFilters array{account_id: int, date_from: string, date_to: string, branch_id: ?int, cost_center_id: ?int, partner_id?: ?int, page?: int, per_page?: int}
 */
final class GeneralLedgerQuery
{
    /** The most lines one file holds by its format, counted before a line is read (screens S2, point 9). */
    public const MAX_LINES = ['xlsx' => 10000, 'pdf' => 5000];

    /**
     * The ids of one account and every account under it in the company (bindings: tenant, id, tenant);
     * union drops a row met twice, so a loop in bad data still ends. CENTER_TREE is the same for cost centers.
     */
    private const ACCOUNT_TREE = 'with recursive tree (id) as (select id from accounts where tenant_id = ? and id = ? '
        .'union select t.id from accounts t join tree on t.parent_id = tree.id where t.tenant_id = ?) select id from tree';

    private const CENTER_TREE = 'with recursive tree (id) as (select id from cost_centers where tenant_id = ? and id = ? '
        .'union select t.id from cost_centers t join tree on t.parent_id = tree.id where t.tenant_id = ?) select id from tree';

    public function __construct(private readonly TenantContext $context) {}

    /** @param  LedgerFilters&array{page: int, per_page: int}  $filters */
    public function run(array $filters): LedgerPage
    {
        // The strip and the page in one read snapshot (InnoDB's repeatable read), so a line posted between them never splits them.
        return DB::transaction(fn () => $this->page($filters));
    }

    /** @param  LedgerFilters&array{page: int, per_page: int}  $filters */
    private function page(array $filters): LedgerPage
    {
        [$meta, $opening, $closing] = $this->meta($filters);
        $rows = $this->lines($filters)->forPage($filters['page'], $filters['per_page'])->get();

        $lines = [];
        foreach ($rows as $row) {
            $lines[] = $this->line($row, $opening);
        }
        // The balance just before the page's first line; a page past the end opens at the closing balance.
        $first = $rows->first();
        [$pageOpening, $pageSide] = self::sided($first === null ? $closing
            : Money::add($opening, Money::sub((string) $first->getAttribute('running'), Money::sub($first->base_debit, $first->base_credit))));

        return new LedgerPage(['page' => $filters['page'], 'per_page' => $filters['per_page'], ...$meta,
            'page_opening_balance' => $pageOpening, 'page_opening_side' => $pageSide], $lines);
    }

    /**
     * The file of every line of the range: $file is given the page, whose lines are read one by one as
     * it is iterated, and its answer is returned. The figures, the lines and the file are made inside one
     * read snapshot, so the closing row always equals the last line. More than MAX_LINES[$format] lines is
     * refused with validation_failed on filter, counted before a line is read: Excel holds 10,000, the PDF
     * 5,000, which Chromium prints within config/export.php's time limit (screens S2, point 9).
     *
     * @template TFile
     *
     * @param  LedgerFilters  $filters
     * @param  'xlsx'|'pdf'  $format
     * @param  Closure(LedgerPage): TFile  $file
     * @return TFile
     */
    public function export(array $filters, string $format, Closure $file): mixed
    {
        return DB::transaction(function () use ($filters, $format, $file) {
            [$meta, $opening] = $this->meta($filters);
            if ($meta['total'] > self::MAX_LINES[$format]) {
                throw ValidationException::withMessages(['filter' => __('export.general_ledger.too_many', ['max' => self::MAX_LINES[$format]], 'ar')]);
            }
            [$balance, $side] = self::sided($opening);

            return $file(new LedgerPage([...$meta, 'page_opening_balance' => $balance, 'page_opening_side' => $side], $this->cursor($filters, $opening)));
        });
    }

    /**
     * The branch's, the cost center's and the partner's names for the bar's choices in words (the print); null for all.
     *
     * @param  LedgerFilters  $filters
     * @return array{branch: ?string, cost_center: ?string, partner: ?string}
     */
    public function names(array $filters): array
    {
        return [
            'branch' => $filters['branch_id'] === null ? null : (string) Branch::query()->whereKey($filters['branch_id'])->value('name'),
            'cost_center' => $filters['cost_center_id'] === null ? null : (string) CostCenter::query()->whereKey($filters['cost_center_id'])->value('name'),
            'partner' => ($filters['partner_id'] ?? null) === null ? null : (string) Partner::query()->whereKey($filters['partner_id'])->value('name'),
        ];
    }

    /**
     * The Excel rows of an export (lang/ar/export.php): the opening row on the range's first day, every
     * line, the closing row on its last day with the range's movement; amounts the four-decimal strings.
     *
     * @param  LedgerFilters  $filters
     * @return Generator<int, list<string>>
     */
    public function rows(LedgerPage $page, array $filters): Generator
    {
        $side = fn (?string $side): string => $side === null ? '' : (string) __("export.general_ledger.sides.{$side}");
        $meta = $page->meta;
        yield [$filters['date_from'], '', (string) __('export.general_ledger.opening'), '', '', '', '', $meta['opening_balance'], $side($meta['opening_side'])];
        foreach ($page as $line) {
            yield [$line['entry_date'], $line['number'], $line['description'], $line['partner']['name'] ?? '', $line['cost_center']['name'] ?? '',
                $line['base_debit'], $line['base_credit'], $line['balance'], $side($line['balance_side'])];
        }
        yield [$filters['date_to'], '', (string) __('export.general_ledger.closing'), '', '', $meta['period_debit'], $meta['period_credit'],
            $meta['closing_balance'], $side($meta['closing_side'])];
    }

    /**
     * @param  LedgerFilters  $filters
     * @return Generator<int, LedgerLine>
     */
    private function cursor(array $filters, string $opening): Generator
    {
        foreach ($this->lines($filters)->cursor() as $row) {
            yield $this->line($row, $opening);
        }
    }

    /**
     * The account, the base currency's code and the figures of the range: two queries.
     *
     * @param  LedgerFilters  $filters
     * @return array{0: array{total: int, currency_code: string, account: array{id: int, code: string, name_ar: string, type: string, normal_balance: string, is_group: bool}, opening_balance: string, opening_side: ?string, period_debit: string, period_credit: string, closing_balance: string, closing_side: ?string}, 1: string, 2: string} the meta, and the signed opening and closing balances
     */
    private function meta(array $filters): array
    {
        $account = Account::query()->select(['id', 'code', 'name_ar', 'type', 'normal_balance', 'is_group'])
            ->selectSub(Currency::query()->select('code')->where('is_base', true)->limit(1), 'currency_code')
            ->findOrFail($filters['account_id']);
        $from = $filters['date_from'];
        $figures = $this->booked($filters)
            ->selectRaw('coalesce(sum(case when journal_entries.entry_date < ? then journal_lines.base_debit - journal_lines.base_credit end), 0) as opening', [$from])
            ->selectRaw('coalesce(sum(case when journal_entries.entry_date >= ? then journal_lines.base_debit end), 0) as period_debit', [$from])
            ->selectRaw('coalesce(sum(case when journal_entries.entry_date >= ? then journal_lines.base_credit end), 0) as period_credit', [$from])
            ->selectRaw('count(case when journal_entries.entry_date >= ? then 1 end) as total', [$from])
            ->firstOrFail();

        $opening = Money::add((string) $figures->getAttribute('opening'));
        $debit = Money::add((string) $figures->getAttribute('period_debit'));
        $credit = Money::add((string) $figures->getAttribute('period_credit'));
        $closing = Money::add($opening, Money::sub($debit, $credit));
        [$openingBalance, $openingSide] = self::sided($opening);
        [$closingBalance, $closingSide] = self::sided($closing);

        return [[
            'total' => (int) $figures->getAttribute('total'),
            'currency_code' => (string) $account->getAttribute('currency_code'),
            'account' => ['id' => $account->id, 'code' => $account->code, 'name_ar' => $account->name_ar, 'type' => $account->type->value,
                'normal_balance' => $account->normal_balance->value, 'is_group' => $account->is_group],
            'opening_balance' => $openingBalance,
            'opening_side' => $openingSide,
            'period_debit' => $debit,
            'period_credit' => $credit,
            'closing_balance' => $closingBalance,
            'closing_side' => $closingSide,
        ], $opening, $closing];
    }

    /**
     * The lines of the range in the fixed order, each with its running sum (debit less credit) from
     * the range's first line: the window is summed over every line of the range before the page is cut.
     *
     * @param  LedgerFilters  $filters
     * @return Builder<JournalLine>
     */
    private function lines(array $filters): Builder
    {
        return $this->booked($filters)
            ->leftJoin('cost_centers', fn (JoinClause $join) => $join->on('cost_centers.id', '=', 'journal_lines.cost_center_id')
                ->on('cost_centers.tenant_id', '=', 'journal_lines.tenant_id'))
            ->leftJoin('partners', fn (JoinClause $join) => $join->on('partners.id', '=', 'journal_lines.partner_id')
                ->on('partners.tenant_id', '=', 'journal_lines.tenant_id'))
            ->where('journal_entries.entry_date', '>=', $filters['date_from'])
            ->select(['journal_lines.journal_entry_id', 'journal_lines.line_no', 'journal_lines.cost_center_id', 'journal_lines.base_debit',
                'journal_lines.base_credit', 'journal_lines.partner_id', 'journal_entries.entry_date', 'journal_entries.number',
                'cost_centers.code as cost_center_code', 'cost_centers.name as cost_center_name', 'partners.name as partner_name'])
            ->selectRaw('coalesce(journal_lines.description, journal_entries.description) as line_description')
            ->selectRaw('sum(journal_lines.base_debit - journal_lines.base_credit) over (order by journal_entries.entry_date, journal_entries.number, journal_lines.line_no'
                .' rows between unbounded preceding and current row) as running')
            ->orderBy('journal_entries.entry_date')
            ->orderBy('journal_entries.number')
            ->orderBy('journal_lines.line_no');
    }

    /**
     * The booked lines of the account (and every account under it) up to the range's end, in the branch
     * and the cost center (and every center under it) when given, their entry joined in the company.
     *
     * @param  LedgerFilters  $filters
     * @return Builder<JournalLine>
     */
    private function booked(array $filters): Builder
    {
        // shortcut: the opening balance sums the account's whole history before the range (journal_lines has no date, so
        // each line meets its entry); the cost grows with the company's age. A period-balance snapshot when it is too slow.
        $tenant = $this->context->id();

        return JournalLine::query()
            ->join('journal_entries', fn (JoinClause $join) => $join->on('journal_entries.id', '=', 'journal_lines.journal_entry_id')
                ->on('journal_entries.tenant_id', '=', 'journal_lines.tenant_id'))
            ->whereIn('journal_entries.status', [JournalEntryStatus::Posted->value, JournalEntryStatus::Reversed->value])
            ->where('journal_entries.entry_date', '<=', $filters['date_to'])
            ->whereRaw('journal_lines.account_id in ('.self::ACCOUNT_TREE.')', [$tenant, $filters['account_id'], $tenant])
            ->when($filters['branch_id'], fn (Builder $q, int $id) => $q->where('journal_entries.branch_id', $id))
            ->when($filters['partner_id'] ?? null, fn (Builder $q, int $id) => $q->where('journal_lines.partner_id', $id))
            ->when($filters['cost_center_id'], fn (Builder $q, int $id) => $q->whereRaw('journal_lines.cost_center_id in ('.self::CENTER_TREE.')',
                [$tenant, $id, $tenant]));
    }

    /** @return LedgerLine */
    private function line(JournalLine $row, string $opening): array
    {
        [$balance, $side] = self::sided(Money::add($opening, (string) $row->getAttribute('running')));

        return [
            'journal_entry_id' => (int) $row->journal_entry_id,
            'line_no' => (int) $row->line_no,
            'entry_date' => substr((string) $row->getAttribute('entry_date'), 0, 10),
            'number' => (string) $row->getAttribute('number'),
            'description' => (string) $row->getAttribute('line_description'),
            'partner' => $row->partner_id === null ? null : ['id' => (int) $row->partner_id, 'name' => (string) $row->getAttribute('partner_name')],
            'cost_center' => $row->cost_center_id === null ? null : ['id' => (int) $row->cost_center_id,
                'code' => (string) $row->getAttribute('cost_center_code'), 'name' => (string) $row->getAttribute('cost_center_name')],
            'base_debit' => $row->base_debit,
            'base_credit' => $row->base_credit,
            'balance' => $balance,
            'balance_side' => $side,
        ];
    }

    /**
     * A signed balance (debit less credit) as the amount without sign and its side: debit, credit, or null at zero.
     *
     * @return array{0: string, 1: ?string}
     */
    private static function sided(string $net): array
    {
        $sign = Money::compare($net, '0');

        return [$sign < 0 ? Money::negate($net) : $net, match ($sign) {
            1 => 'debit', -1 => 'credit', default => null
        }];
    }
}

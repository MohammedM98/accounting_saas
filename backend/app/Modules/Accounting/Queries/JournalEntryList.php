<?php

namespace App\Modules\Accounting\Queries;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Core\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

/**
 * The journal entries of S2-05 (GET /api/v1/journal-entries) in the current company: one page with
 * the branch's and the author's names joined and lines_count from one subquery, so a page is a count
 * and one select (no query per row). The sort's ties fall to the number, then the id, newest first
 * by default, so a page never repeats or skips a row.
 */
final class JournalEntryList
{
    /** The sortable columns of the contract, each also descending with '-'. */
    public const SORTS = ['entry_date', 'number', 'total_debit', 'posted_at'];

    /** The most rows one Excel file holds (screens S2, point 9). */
    public const MAX_EXPORT = 10000;

    public function __construct(private readonly TenantContext $context) {}

    /**
     * @param  array{sort: string, page: int, per_page: int, search?: ?string, status?: ?string, type?: ?string, branch_id?: ?int, account_id?: ?int, partner_id?: ?int, date_from?: ?string, date_to?: ?string}  $filters
     * @return LengthAwarePaginator<int, JournalEntry> each row with branch_name, creator_name and lines_count
     */
    public function page(array $filters): LengthAwarePaginator
    {
        return $this->query($filters)->paginate($filters['per_page'], ['*'], 'page', $filters['page']);
    }

    /**
     * Every row of the filters in the list's order as the cells of S2-05's Excel file (lang/ar/export.php):
     * a draft reads «مسودة» for its number and «—» for its amount, as the screen shows it; the amount
     * is the stored four-decimal string; the date yyyy-mm-dd, the posting moment to the minute in the
     * company's time zone. More than MAX_EXPORT rows is refused with validation_failed on filter,
     * counted before a row is read (screens S2, point 9).
     *
     * @param  array{sort: string, search?: ?string, status?: ?string, type?: ?string, branch_id?: ?int, account_id?: ?int, partner_id?: ?int, date_from?: ?string, date_to?: ?string}  $filters
     * @return list<list<string>>
     */
    public function export(array $filters): array
    {
        $tooMany = fn () => ValidationException::withMessages(['filter' => __('export.journal_entries.too_many', ['max' => self::MAX_EXPORT], 'ar')]);
        if ($this->query($filters)->count() > self::MAX_EXPORT) {
            throw $tooMany();
        }
        // One row past the limit is read, so drafts saved between the count and the read never make the file longer.
        $entries = $this->query($filters)->limit(self::MAX_EXPORT + 1)->get();
        if ($entries->count() > self::MAX_EXPORT) {
            throw $tooMany();
        }
        $timezone = (string) Tenant::query()->whereKey($this->context->id())->value('timezone');
        $text = fn (string $key) => (string) __("export.journal_entries.{$key}");

        return array_values($entries->map(function (JournalEntry $entry) use ($timezone, $text): array {
            $draft = $entry->status === JournalEntryStatus::Draft;

            return [
                $draft ? $text('statuses.draft') : (string) $entry->number,
                $entry->entry_date->toDateString(),
                $entry->description,
                (string) $entry->reference,
                $text("types.{$entry->type->value}"),
                $text("statuses.{$entry->status->value}"),
                $draft ? '—' : $entry->total_debit,
                (string) (int) $entry->getAttribute('lines_count'),
                (string) $entry->getAttribute('branch_name'),
                (string) $entry->getAttribute('creator_name'),
                (string) $entry->posted_at?->copy()->setTimezone($timezone)->format('Y-m-d H:i'),
            ];
        })->all());
    }

    /**
     * @param  array{sort: string, search?: ?string, status?: ?string, type?: ?string, branch_id?: ?int, account_id?: ?int, partner_id?: ?int, date_from?: ?string, date_to?: ?string}  $filters
     * @return Builder<JournalEntry>
     */
    private function query(array $filters): Builder
    {
        $direction = str_starts_with($filters['sort'], '-') ? 'desc' : 'asc';
        $search = isset($filters['search']) ? '%'.addcslashes($filters['search'], '\\%_').'%' : null;

        return JournalEntry::query()
            ->leftJoin('branches', fn (JoinClause $join) => $join->on('branches.id', '=', 'journal_entries.branch_id')
                ->on('branches.tenant_id', '=', 'journal_entries.tenant_id'))
            ->leftJoin('users', fn (JoinClause $join) => $join->on('users.id', '=', 'journal_entries.created_by')
                ->on('users.tenant_id', '=', 'journal_entries.tenant_id'))
            ->select('journal_entries.*', 'branches.name as branch_name', 'users.name as creator_name')
            ->selectSub(JournalLine::query()->selectRaw('count(*)')->whereColumn('journal_lines.journal_entry_id', 'journal_entries.id'), 'lines_count')
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('journal_entries.status', $status))
            ->when($filters['type'] ?? null, fn (Builder $q, string $type) => $q->where('journal_entries.type', $type))
            ->when($filters['branch_id'] ?? null, fn (Builder $q, int $id) => $q->where('journal_entries.branch_id', $id))
            ->when($filters['date_from'] ?? null, fn (Builder $q, string $date) => $q->where('journal_entries.entry_date', '>=', $date))
            ->when($filters['date_to'] ?? null, fn (Builder $q, string $date) => $q->where('journal_entries.entry_date', '<=', $date))
            ->when($filters['account_id'] ?? null, fn (Builder $q, int $id) => $q->whereIn('journal_entries.id',
                JournalLine::query()->select('journal_entry_id')->where('account_id', $id)))
            ->when($filters['partner_id'] ?? null, fn (Builder $q, int $id) => $q->whereIn('journal_entries.id',
                JournalLine::query()->select('journal_entry_id')->where('partner_id', $id)))
            ->when($search, fn (Builder $q, string $like) => $q->where(fn (Builder $match) => $match->where('journal_entries.number', 'like', $like)
                ->orWhere('journal_entries.description', 'like', $like)->orWhere('journal_entries.reference', 'like', $like)))
            ->orderBy('journal_entries.'.ltrim($filters['sort'], '-'), $direction)
            ->orderBy('journal_entries.number', $direction)
            ->orderBy('journal_entries.id', $direction);
    }

    /** The base currency's code, the list's meta.currency_code. */
    public function currencyCode(): string
    {
        return (string) Currency::query()->where('is_base', true)->value('code');
    }
}

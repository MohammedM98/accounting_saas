<?php

namespace App\Modules\Accounting\Queries;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator;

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

    /**
     * @param  array{sort: string, page: int, per_page: int, search?: ?string, status?: ?string, type?: ?string, branch_id?: ?int, account_id?: ?int, date_from?: ?string, date_to?: ?string}  $filters
     * @return LengthAwarePaginator<int, JournalEntry> each row with branch_name, creator_name and lines_count
     */
    public function page(array $filters): LengthAwarePaginator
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
            ->when($search, fn (Builder $q, string $like) => $q->where(fn (Builder $match) => $match->where('journal_entries.number', 'like', $like)
                ->orWhere('journal_entries.description', 'like', $like)->orWhere('journal_entries.reference', 'like', $like)))
            ->orderBy('journal_entries.'.ltrim($filters['sort'], '-'), $direction)
            ->orderBy('journal_entries.number', $direction)
            ->orderBy('journal_entries.id', $direction)
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page']);
    }

    /** The base currency's code, the list's meta.currency_code. */
    public function currencyCode(): string
    {
        return (string) Currency::query()->where('is_base', true)->value('code');
    }
}

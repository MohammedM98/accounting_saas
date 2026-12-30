<?php

namespace App\Modules\Accounting\Queries;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\JournalLine;
use App\Support\Money;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * What the journal says about accounts (docs/packages/PK-05.md section 1): whether an account has a
 * booked line (has_postings, V-03), and the base balances of a page of the tree (S2-01). A booked line
 * is one of a posted or reversed entry; a draft's lines never count.
 */
final class AccountPostings
{
    public function __construct(private readonly TenantContext $context) {}

    public function has(Account $account): bool
    {
        return self::booked()->where('journal_lines.account_id', $account->id)->exists();
    }

    /**
     * The base balance of each account of $page with all its descendants, from the booked lines dated
     * up to $date: one recursive query over the page's subtrees, grouped by the page's accounts.
     *
     * @param  iterable<Account>  $page
     * @return array<int, array{balance: string, balance_side: ?string}> by account id; 0.0000 with side null when zero
     */
    public function balances(iterable $page, string $date): array
    {
        $ids = [];
        foreach ($page as $account) {
            $ids[] = (int) $account->id;
        }
        if ($ids === []) {
            return [];
        }

        // tree (root, id): each page account and every account under it. union (not union all) drops a row
        // met twice, so a loop in bad data still ends.
        $tree = 'with recursive tree (root, id, tenant_id) as ('
            .'select id, id, tenant_id from accounts where tenant_id = ? and id in ('.implode(',', array_fill(0, count($ids), '?')).') '
            .'union select tree.root, a.id, a.tenant_id from accounts a join tree on a.parent_id = tree.id and a.tenant_id = tree.tenant_id'
            .') select root, id, tenant_id from tree';
        $nets = self::booked()
            ->joinSub($tree, 'tree', fn (JoinClause $join) => $join->on('tree.id', '=', 'journal_lines.account_id')
                ->on('tree.tenant_id', '=', 'journal_lines.tenant_id'))
            ->addBinding([$this->context->id(), ...$ids], 'join')
            ->where('journal_entries.entry_date', '<=', $date)
            ->groupBy('tree.root')
            ->selectRaw('tree.root as root, sum(journal_lines.base_debit) - sum(journal_lines.base_credit) as net')
            ->pluck('net', 'root');

        $balances = [];
        foreach ($ids as $id) {
            $net = Money::add($nets[$id] ?? '0');
            $sign = Money::compare($net, '0');
            $balances[$id] = ['balance' => $sign < 0 ? Money::negate($net) : $net,
                'balance_side' => match ($sign) {
                    1 => 'debit', -1 => 'credit', default => null
                }];
        }

        return $balances;
    }

    /** @return Builder<JournalLine> the lines of posted and reversed entries, their entry joined in the company */
    public static function booked(): Builder
    {
        return JournalLine::query()
            ->join('journal_entries', fn (JoinClause $join) => $join->on('journal_entries.id', '=', 'journal_lines.journal_entry_id')
                ->on('journal_entries.tenant_id', '=', 'journal_lines.tenant_id'))
            ->whereIn('journal_entries.status', [JournalEntryStatus::Posted->value, JournalEntryStatus::Reversed->value]);
    }

    /**
     * booked() for a locking exists(): the lines are read and locked first, then their entry, drafts too, so the read waits
     * for a post of one of those drafts, and that post for this transaction. Left to its statistics, MySQL may start from
     * the posted entries and lock no draft (V-15, V-17).
     *
     * @return Builder<JournalLine>
     */
    public static function bookedLocked(): Builder
    {
        return self::booked()->sharedLock()->selectRaw('/*+ JOIN_FIXED_ORDER() */ 1');
    }
}

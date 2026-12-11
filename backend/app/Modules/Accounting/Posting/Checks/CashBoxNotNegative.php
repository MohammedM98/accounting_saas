<?php

namespace App\Modules\Accounting\Posting\Checks;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Queries\AccountPostings;
use App\Modules\Trade\Enums\CashAccountType;
use App\Modules\Trade\Models\CashAccount;
use App\Support\Exceptions\ApiException;
use App\Support\Money;

/**
 * The PostingService part of V-29 (docs/packages/PK-06.md section 1, decisions 131 and 144): an entry
 * that credits the ledger account of a cash box (type cash, active or not) is refused with 409
 * cash_box_negative when that ledger would end any day from the entry's date onward below zero, the
 * balance before the date counted. A bank is never checked. Called by PostingService after the period
 * and before the number: the credited ledgers of cash accounts FOR SHARE by id (the order CashAccountService
 * locks in: the ledger, then the cash account), then their cash boxes FOR UPDATE by id (decision 94 (5)).
 * An entry that credits no cash account's ledger takes no lock.
 */
final class CashBoxNotNegative
{
    /** @param  array<int, array<string, mixed>>  $lines  account_id, debit, credit */
    public function check(string $date, array $lines): void
    {
        $net = [];
        $credited = [];
        foreach ($lines as $line) {
            $id = (int) $line['account_id'];
            $credit = self::side($line['credit'] ?? null);
            $net[$id] = Money::add($net[$id] ?? '0', Money::sub(self::side($line['debit'] ?? null), $credit));
            if (Money::compare($credit, '0') > 0) {
                $credited[$id] = $id;
            }
        }
        // Which credited accounts carry a cash account, box or bank (a bank may have just become a box).
        $ledgers = $credited === [] ? [] : CashAccount::query()->whereIn('account_id', $credited)->pluck('account_id')->all();
        if ($ledgers === []) {
            return;
        }
        Account::query()->whereKey($ledgers)->orderBy('id')->sharedLock()->pluck('id');
        $boxes = CashAccount::query()->whereIn('account_id', $ledgers)->where('type', CashAccountType::Cash->value)
            ->orderBy('id')->lockForUpdate()->pluck('account_id');
        foreach ($boxes as $ledger) {
            if (Money::compare(self::lowestDay((int) $ledger, $date, $net[(int) $ledger]), '0') < 0) {
                throw new ApiException('cash_box_negative', 409);
            }
        }
    }

    /**
     * The lowest balance $ledger ends a day with from $from onward, in its own currency, with $added (the entry
     * being posted) on $from and every later day; $from's own day counts even when no line falls on it. One
     * query: each day's net and running balance over every booked line, read with a locking read (the latest
     * committed, not the snapshot), then the lowest from $from on. With no $from, every day of the ledger.
     */
    public static function lowestDay(int $ledger, string $from = '1000-01-01', string $added = '0'): string
    {
        $days = AccountPostings::booked()->where('journal_lines.account_id', $ledger)
            ->groupBy('journal_lines.tenant_id', 'journal_entries.entry_date')
            ->selectRaw('journal_lines.tenant_id, journal_entries.entry_date as day, sum(journal_lines.debit) - sum(journal_lines.credit) as net')
            ->selectRaw('sum(sum(journal_lines.debit) - sum(journal_lines.credit)) over (order by journal_entries.entry_date) as running')
            ->sharedLock();
        // A day from $from on ends at running; a day after $from opens at running - net, the close of the day before
        // (the balance before $from when no line falls on $from); with no day from $from on, the last close. The days
        // keep the name journal_lines and their tenant_id, so the company scope holds on the outer query too.
        $lowest = JournalLine::query()->fromSub($days, 'journal_lines')
            ->selectRaw('least(coalesce(min(case when day >= ? then running end), sum(net)), '
                .'coalesce(min(case when day > ? then running - net end), sum(net))) as lowest', [$from, $from])
            ->value('lowest');

        return Money::add($lowest ?? '0', $added);
    }

    private static function side(mixed $amount): string
    {
        return $amount === null || $amount === '' ? '0' : (string) $amount;
    }
}

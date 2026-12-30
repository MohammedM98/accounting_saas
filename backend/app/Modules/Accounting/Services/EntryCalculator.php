<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\Currency;
use App\Support\InvalidAmount;
use App\Support\Money;

/**
 * Base amounts, totals and the rounding line of a journal entry (conventions C2, R-01, V-08).
 * Pure: no database. The line amounts were already checked against their currency's places
 * (decision 95), so only the base amounts are rounded. The rounding account's id is given by the
 * caller, which reads it (decision 101). Values are passed to Money as sent, so a float, an int or
 * a missing rate on a foreign line is refused with InvalidAmount, never cast.
 */
final class EntryCalculator
{
    /** The largest base difference that is rounding, not an error (conventions C2); an invoice's or a return's grows, see roundingLimit(). */
    private const ROUNDING_LIMIT = '0.05';

    /**
     * @param  list<array<string, mixed>>  $lines  currency_id, exchange_rate, debit, credit, each as sent (see the class)
     */
    public function calculate(array $lines, Currency $base, int $roundingAccountId, JournalEntryType $type): EntryTotals
    {
        $places = $base->decimal_places;
        $totalDebit = $totalCredit = '0.0000';
        $foreign = false;
        $out = [];

        foreach ($lines as $line) {
            $isBase = (int) $line['currency_id'] === $base->id;
            $foreign = $foreign || ! $isBase;
            $rate = $isBase ? Currency::BASE_RATE : ($line['exchange_rate'] ?? throw InvalidAmount::of(null));
            $debit = Money::mul(self::side($line['debit'] ?? null), $rate, $places);
            $credit = Money::mul(self::side($line['credit'] ?? null), $rate, $places);
            $totalDebit = Money::add($totalDebit, $debit);
            $totalCredit = Money::add($totalCredit, $credit);
            $out[] = ['base_debit' => $debit, 'base_credit' => $credit];
        }

        $difference = Money::sub($totalDebit, $totalCredit);
        $debitSide = str_starts_with($difference, '-');
        $size = $debitSide ? Money::negate($difference) : $difference;
        $rounding = null;
        if ($foreign && ! Money::isZero($difference) && Money::compare($size, self::roundingLimit($type, count($lines), $places)) <= 0) {
            $rounding = [
                'account_id' => $roundingAccountId,
                'base_debit' => $debitSide ? $size : '0.0000',
                'base_credit' => $debitSide ? '0.0000' : $size,
            ];
        }

        return new EntryTotals($out, $totalDebit, $totalCredit, $difference, $rounding, $rounding !== null || Money::isZero($difference));
    }

    /**
     * Decision 165: each line's base amount is off by half the base currency's smallest unit at most, so an invoice or a
     * return that balances in its own currency never differs by more than that for each of its lines. Every other entry,
     * a manual one above all, whose amounts a user types, keeps ROUNDING_LIMIT.
     */
    private static function roundingLimit(JournalEntryType $type, int $lines, int $places): string
    {
        $grows = [JournalEntryType::SalesInvoice, JournalEntryType::PurchaseInvoice, JournalEntryType::SalesReturn, JournalEntryType::PurchaseReturn];
        if (! in_array($type, $grows, true)) {
            return self::ROUNDING_LIMIT;
        }
        $grown = Money::mul((string) $lines, '0.'.str_repeat('0', $places).'5');

        return Money::compare($grown, self::ROUNDING_LIMIT) > 0 ? $grown : self::ROUNDING_LIMIT;
    }

    /** An empty side is zero; anything else goes to Money as sent, so a float or int is refused there. */
    private static function side(mixed $amount): mixed
    {
        return $amount === null || $amount === '' ? '0' : $amount;
    }
}

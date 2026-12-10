<?php

namespace App\Modules\Accounting\Services;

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
    /** The largest base difference that is rounding, not an error (conventions C2). */
    public const ROUNDING_LIMIT = '0.05';

    /**
     * @param  list<array{currency_id: int|string, exchange_rate?: string|null, debit?: string|null, credit?: string|null}>  $lines
     */
    public function calculate(array $lines, Currency $base, int $roundingAccountId): EntryTotals
    {
        $places = $base->decimal_places;
        $totalDebit = $totalCredit = '0';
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
        if ($foreign && ! Money::isZero($difference) && Money::compare($size, self::ROUNDING_LIMIT) <= 0) {
            $rounding = [
                'account_id' => $roundingAccountId,
                'base_debit' => $debitSide ? $size : '0.0000',
                'base_credit' => $debitSide ? '0.0000' : $size,
            ];
        }

        return new EntryTotals($out, $totalDebit, $totalCredit, $difference, $rounding, $rounding !== null || Money::isZero($difference));
    }

    /** An empty side is zero; anything else goes to Money as sent, so a float or int is refused there. */
    private static function side(mixed $amount): mixed
    {
        return $amount === null || $amount === '' ? '0' : $amount;
    }
}

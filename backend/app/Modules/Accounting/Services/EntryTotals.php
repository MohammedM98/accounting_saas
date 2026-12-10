<?php

namespace App\Modules\Accounting\Services;

/**
 * What EntryCalculator returns. Amounts are four-decimal strings. totalDebit, totalCredit and
 * difference (debit minus credit) are before the rounding line; balanced is after it.
 */
final readonly class EntryTotals
{
    /**
     * @param  list<array{base_debit: string, base_credit: string}>  $lines  in the order given
     * @param  array{account_id: int|null, base_debit: string, base_credit: string}|null  $roundingLine
     */
    public function __construct(
        public array $lines,
        public string $totalDebit,
        public string $totalCredit,
        public string $difference,
        public ?array $roundingLine,
        public bool $balanced,
    ) {}
}

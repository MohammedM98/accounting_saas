<?php

namespace Tests\Arch\fixtures\money\Modules\Trade\Services;

use App\Support\Money;

class Totals
{
    public float $rateUsed = 0;

    /** @param array<string, string> $line */
    public function wrong(string $amount, array $line, string $exchangeRate, int $count): float
    {
        $total = (float) $amount;
        $base = floatval($amount) * 2;
        $total += 1;
        $shown = number_format($base, 2).round($total, 2);
        $sum = $line['debit'] - $line['credit'];
        $converted = $this->balance() * $exchangeRate;
        $share = $count * ($amount) + $count * (string) $amount;
        $left = $amount % 3 + $amount ** 2;

        return $sum + $converted;
    }

    /** These are allowed: Money calculates, and the names are not amounts. */
    public function right(string $amount, int $count): string
    {
        $generated = $count + 1;
        $separate = $generated * 2;

        return Money::round(Money::add($amount, (string) $separate), 2);
    }

    public function balance(): string
    {
        return '0.0000';
    }
}

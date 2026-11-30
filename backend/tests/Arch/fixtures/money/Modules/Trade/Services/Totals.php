<?php

namespace Tests\Arch\fixtures\money\Modules\Trade\Services;

use App\Support\Money;
use Tests\Arch\fixtures\tenancy\Modules\Trade\Models\Invoice;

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

    /** Floats by name, sums that return floats, and bcmath outside Money (ponytail-audit, PK-00-P7-01). */
    public function alsoWrong(object $lines, string $cost, string $tax, int $costCenterId, int $taxCount, int $fee_ids): string
    {
        $casts = ['total' => 'float', 'rate' => 'double', 'fee' => 'real'];
        $sum = $lines->sum('debit').$lines->avg('credit').$lines->average('total');
        $flat = array_sum([$cost]).array_product([$tax]).bcadd($cost, $tax, 2);
        $net = $cost - $tax;
        $static = Invoice::sum('total');
        $notAmounts = $costCenterId + 1 + $taxCount - $fee_ids;

        return $sum.$flat.$net.$static.$notAmounts.count($casts);
    }
}

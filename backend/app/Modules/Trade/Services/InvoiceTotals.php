<?php

namespace App\Modules\Trade\Services;

/**
 * What InvoiceCalculator returns (V-23). Amounts are four-decimal strings, each line rounded to the
 * invoice currency's places; the totals are sums of the lines, base_total in the base currency's places.
 */
final readonly class InvoiceTotals
{
    /**
     * @param  list<array{discount_amount: string, line_subtotal: string, tax_amount: string, line_total: string, ...}>  $lines  in the order given; a return's keep the fields ReturnLines gave them
     */
    public function __construct(
        public array $lines,
        public string $subtotal,
        public string $discountTotal,
        public string $taxTotal,
        public string $total,
        public string $baseTotal,
    ) {}
}

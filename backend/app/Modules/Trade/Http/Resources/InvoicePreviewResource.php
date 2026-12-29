<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Accounting\Models\Period;
use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Queries\PartnerBalances;
use App\Modules\Trade\Services\InvoiceTotals;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The answer of POST /api/v1/invoices/preview (screens S3-06 part 5): the read lines by line_no with their
 * amounts, the totals, the due date proposed from the party's payment terms, the period of the date, and for
 * a sales invoice to a customer the credit warning (decision 146 (5)): the customer's base receivable balance
 * from PartnerBalances, signed, plus this invoice's base_total, strictly above its credit_limit; a warning that
 * blocks nothing (screens S3 point 7). A return has no due date and no warning; each of its lines also gives what is
 * left to return of it (S3-11). Money as four-decimal strings (R-09).
 */
final class InvoicePreviewResource extends JsonResource
{
    /** @param  array<int, string>  $rates  the tax rate of each read line, by line_no, in the order of $totals->lines, or of none */
    public function __construct(
        InvoiceTotals $totals,
        private readonly array $rates,
        private readonly ?Partner $partner,
        private readonly bool $sales,
        private readonly ?string $date,
        private readonly ?Period $period,
    ) {
        parent::__construct($totals);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var InvoiceTotals $totals */
        $totals = $this->resource;
        $balance = $limit = null;
        if ($this->sales && $this->partner?->is_customer) {
            $held = app(PartnerBalances::class)->forPartner($this->partner);
            $balance = Money::add($held['receivable_side'] === 'credit' ? Money::negate((string) $held['receivable_balance'])
                : ($held['receivable_balance'] ?? '0'), $totals->baseTotal);
            $limit = $this->partner->credit_limit;
        }
        $terms = $this->partner?->payment_terms_days;
        $rates = $totals->lines === [] ? [] : $this->rates; // no line read when the totals overflowed (InvoiceService::preview)

        return [
            'items' => array_map(fn (int $no, string $rate, array $line) => ['line_no' => $no, 'tax_rate' => Money::format($rate), ...$line],
                array_keys($rates), array_values($rates), $totals->lines),
            'subtotal' => $totals->subtotal,
            'discount_total' => $totals->discountTotal,
            'tax_total' => $totals->taxTotal,
            'total' => $totals->total,
            'base_total' => $totals->baseTotal,
            'proposed_due_date' => $this->date === null || $terms === null ? null : CarbonImmutable::parse($this->date)->addDays($terms)->toDateString(),
            'partner_balance' => $balance,
            'credit_limit' => $limit,
            'over_credit_limit' => $balance !== null && $limit !== null && Money::compare($balance, $limit) > 0,
            'period' => $this->period === null ? null : ['id' => $this->period->id, 'name' => $this->period->name],
        ];
    }
}

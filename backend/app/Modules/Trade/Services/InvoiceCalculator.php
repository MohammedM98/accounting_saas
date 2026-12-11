<?php

namespace App\Modules\Trade\Services;

use App\Modules\Accounting\Models\Currency;
use App\Support\Exceptions\ApiException;
use App\Support\InvalidAmount;
use App\Support\Money;

/**
 * The amounts of an invoice's lines and its totals (V-23, conventions C2). Pure: no database, Money
 * only, each line rounded half up to the invoice currency's places. Without tax-inclusive prices
 * `line_subtotal = round(q × p) − d` and `tax = round(line_subtotal × rate / 100)`; with them
 * `line_total = round(q × p) − d` and `tax = round(line_total × rate / (100 + rate))`. The discount
 * is on the currency's places (decision 95), so `round(q × p) − d` is `round(q × p − d)`. Values go
 * to Money as sent, so a float is refused with InvalidAmount, never cast.
 */
final class InvoiceCalculator
{
    /**
     * @param  list<array<string, mixed>>  $items  quantity, unit_price, discount_amount (empty is 0), tax_rate (empty is no tax)
     * @param  string  $rate  the invoice's exchange rate; the base currency counts at 1 whatever is sent
     */
    public function calculate(array $items, bool $pricesIncludeTax, Currency $currency, string $rate, Currency $base): InvoiceTotals
    {
        $places = $currency->decimal_places;
        $subtotal = $discountTotal = $taxTotal = $total = '0.0000';
        $lines = [];

        foreach ($items as $n => $item) {
            $amount = Money::mul($item['unit_price'] ?? null, $item['quantity'] ?? null, $places);
            $discount = self::orZero($item['discount_amount'] ?? null);
            if (Money::compare(Money::round($discount, $places), $discount) !== 0) {
                throw InvalidAmount::of($discount);
            }
            if (Money::compare($discount, '0') < 0 || Money::compare($discount, $amount) > 0) {
                throw new ApiException('invoice_lines_invalid', 422, ["items.{$n}.discount_amount" => [__('errors.invoice_lines_invalid', [], 'ar')]]);
            }
            $net = Money::sub($amount, $discount);
            $taxRate = self::orZero($item['tax_rate'] ?? null);

            if ($pricesIncludeTax) {
                $tax = Money::share($net, $taxRate, Money::add('100', $taxRate), $places);
                $line = ['line_subtotal' => Money::sub($net, $tax), 'tax_amount' => $tax, 'line_total' => $net];
            } else {
                $tax = Money::share($net, $taxRate, '100', $places);
                $line = ['line_subtotal' => $net, 'tax_amount' => $tax, 'line_total' => Money::add($net, $tax)];
            }

            $lines[] = ['discount_amount' => Money::format($discount), ...$line];
            $subtotal = Money::add($subtotal, $line['line_subtotal']);
            $discountTotal = Money::add($discountTotal, $discount);
            $taxTotal = Money::add($taxTotal, $line['tax_amount']);
            $total = Money::add($total, $line['line_total']);
        }

        $rate = $currency->id === $base->id ? Currency::BASE_RATE : $rate;

        return new InvoiceTotals($lines, $subtotal, $discountTotal, $taxTotal, $total, Money::mul($total, $rate, $base->decimal_places));
    }

    /** An empty value is zero; anything else goes to Money as sent, so a float is refused there. */
    private static function orZero(mixed $value): mixed
    {
        return $value === null || $value === '' ? '0' : $value;
    }
}

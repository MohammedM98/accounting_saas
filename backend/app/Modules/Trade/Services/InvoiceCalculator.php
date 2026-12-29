<?php

namespace App\Modules\Trade\Services;

use App\Modules\Accounting\Models\Currency;
use App\Support\Exceptions\ApiException;
use App\Support\Money;

/**
 * The amounts of an invoice's lines and its totals (V-23, conventions C2). Pure: no database, Money
 * only, each line rounded half up to the invoice currency's places. Without tax-inclusive prices
 * `line_subtotal = round(q × p) − d` and `tax = round(line_subtotal × rate / 100)`; with them
 * `line_total = round(q × p) − d` and `tax = round(line_total × rate / (100 + rate))`. The discount
 * is on the currency's places (decision 95, else `invalid_amount`), so `round(q × p) − d` is
 * `round(q × p − d)`. The quantity above zero and the price of zero or more are V-20's, checked by
 * the caller's item rules first. Values go to Money as sent, so a float is refused with
 * InvalidAmount, never cast.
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
        $lines = [];

        foreach ($items as $n => $item) {
            $amount = Money::mul($item['unit_price'] ?? null, $item['quantity'] ?? null, $places);
            $discount = self::orZero($item['discount_amount'] ?? null);
            if (Money::compare(Money::round($discount, $places), $discount) !== 0) {
                throw self::refused('invalid_amount', $n);
            }
            // Up to quantity × unit_price itself (four places hold it to within half a ten-thousandth).
            if (Money::compare($discount, '0') < 0 || Money::compare($discount, Money::mul($item['unit_price'], $item['quantity'])) > 0) {
                throw self::refused('invoice_lines_invalid', $n);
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
        }

        return $this->totals($lines, $currency, $rate, $base);
    }

    /**
     * The totals of lines whose amounts are known: what calculate() worked out, or a return's shares (ReturnLines).
     *
     * @param  list<array{discount_amount: string, line_subtotal: string, tax_amount: string, line_total: string, ...}>  $lines
     */
    public function totals(array $lines, Currency $currency, string $rate, Currency $base): InvoiceTotals
    {
        $subtotal = $discountTotal = $taxTotal = $total = '0.0000';
        foreach ($lines as $line) {
            $subtotal = Money::add($subtotal, $line['line_subtotal']);
            $discountTotal = Money::add($discountTotal, $line['discount_amount']);
            $taxTotal = Money::add($taxTotal, $line['tax_amount']);
            $total = Money::add($total, $line['line_total']);
        }

        $rate = $currency->id === $base->id ? Currency::BASE_RATE : $rate;

        return new InvoiceTotals($lines, $subtotal, $discountTotal, $taxTotal, $total, Money::mul($total, $rate, $base->decimal_places));
    }

    private static function refused(string $code, int|string $n): ApiException
    {
        return new ApiException($code, 422, ["items.{$n}.discount_amount" => [__("errors.{$code}", [], 'ar')]]);
    }

    /** An empty value is zero; anything else goes to Money as sent, so a float is refused there. */
    private static function orZero(mixed $value): mixed
    {
        return $value === null || $value === '' ? '0' : $value;
    }
}

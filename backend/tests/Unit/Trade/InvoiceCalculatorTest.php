<?php

namespace Tests\Unit\Trade\InvoiceCalculator;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Trade\Services\InvoiceCalculator;
use App\Modules\Trade\Services\InvoiceTotals;
use App\Support\Exceptions\ApiException;
use App\Support\InvalidAmount;
use Illuminate\Support\Facades\DB;

/*
| InvoiceCalculator of PK-07's contract (V-23, conventions C2): each line rounded half up to the
| invoice currency's places, without tax `line_subtotal = round(q × p − d)` and
| `tax = round(line_subtotal × rate / 100)`, with tax-inclusive prices `line_total = round(q × p − d)`
| and `tax = round(line_total × rate / (100 + rate))`; totals are sums of the rounded lines;
| `base_total = round(total × rate)` to the base currency's places, rate 1 for the base currency.
| No database: the currencies are built in memory.
*/

const ILS = 1;
const USD = 2;
const JOD = 3;
const XAU = 4;

function currency(int $id, string $code, int $places, bool $base = false): Currency
{
    return (new Currency)->forceFill(['id' => $id, 'code' => $code, 'decimal_places' => $places, 'is_base' => $base]);
}

function ils(): Currency
{
    return currency(ILS, 'ILS', 2, true);
}

/** @return array{quantity: string, unit_price: string, discount_amount: string, tax_rate: string|null} */
function item(string $quantity, string $price, string $discount = '0', ?string $rate = '16.0000'): array
{
    return ['quantity' => $quantity, 'unit_price' => $price, 'discount_amount' => $discount, 'tax_rate' => $rate];
}

/** @param  list<array<string, mixed>>  $items */
function calc(array $items, bool $inclusive = false, ?Currency $currency = null, string $rate = '1'): InvoiceTotals
{
    return (new InvoiceCalculator)->calculate($items, $inclusive, $currency ?? ils(), $rate, ils());
}

/** @return array{string, string, string} */
function line(InvoiceTotals $totals, int $n = 0): array
{
    $line = $totals->lines[$n];

    return [$line['line_subtotal'], $line['tax_amount'], $line['line_total']];
}

it('3 × 333.33 at 16% is 999.99, 160.00 and 1159.99', function () {
    $totals = calc([item('3', '333.33')]);

    expect(line($totals))->toBe(['999.9900', '160.0000', '1159.9900'])
        ->and([$totals->subtotal, $totals->discountTotal, $totals->taxTotal, $totals->total, $totals->baseTotal])
        ->toBe(['999.9900', '0.0000', '160.0000', '1159.9900', '1159.9900']);
});

it('inclusive 116.00 at 16% is 100.00 and 16.00', function () {
    $totals = calc([item('1', '116.00')], inclusive: true);

    expect(line($totals))->toBe(['100.0000', '16.0000', '116.0000'])
        ->and([$totals->subtotal, $totals->taxTotal, $totals->total])->toBe(['100.0000', '16.0000', '116.0000']);
});

it('inclusive 100.00 at 16% rounds the tax to 13.79 and the net to 86.21', function () {
    // 100 × 16 / 116 = 13.7931…
    expect(line(calc([item('1', '100.00')], inclusive: true)))->toBe(['86.2100', '13.7900', '100.0000']);
});

it('10 × 50.00 less 50.00 at 16% is 450.00, 72.00 and 522.00', function () {
    $totals = calc([item('10', '50.00', '50.00')]);

    expect(line($totals))->toBe(['450.0000', '72.0000', '522.0000'])
        ->and($totals->lines[0]['discount_amount'])->toBe('50.0000')
        ->and([$totals->subtotal, $totals->discountTotal, $totals->taxTotal, $totals->total])
        ->toBe(['450.0000', '50.0000', '72.0000', '522.0000']);
});

it('a discount above the line amount is refused', function (string $discount) {
    $refused = null;
    try {
        calc([item('1', '10.00', '0'), item('10', '5.00', $discount)]);
    } catch (ApiException $e) {
        $refused = $e;
    }

    expect($refused?->errorCode)->toBe('invoice_lines_invalid')
        ->and($refused?->status)->toBe(422)
        ->and(array_keys($refused->errors ?? []))->toBe(['items.1.discount_amount']);
})->with(['above the line' => '50.01', 'below zero' => '-0.01']);

it('the discount is held to quantity × price before rounding', function () {
    // JOD 3 × 0.3335 = 1.0005, shown as 1.001: a discount of 1.001 is above the line.
    expect(fn () => calc([item('3', '0.3335', '1.001')], currency: currency(JOD, 'JOD', 3), rate: '5.2000'))
        ->toThrow(ApiException::class, 'invoice_lines_invalid');
});

it('a discount finer than the currency is refused with invalid_amount', function (string $discount) {
    $refused = null;
    try {
        calc([item('3', '1', $discount)]);
    } catch (ApiException $e) {
        $refused = $e;
    }

    expect($refused?->errorCode)->toBe('invalid_amount')
        ->and(array_keys($refused->errors ?? []))->toBe(['items.0.discount_amount']);
})->with(['0.005', '-0.005']);

it('a discount equal to the line amount gives a zero line', function () {
    expect(line(calc([item('10', '5.00', '50.00')])))->toBe(['0.0000', '0.0000', '0.0000']);
});

it('a line without tax has tax 0', function (?string $rate) {
    $totals = calc([item('2', '12.50', '0', $rate)]);

    expect(line($totals))->toBe(['25.0000', '0.0000', '25.0000'])
        ->and($totals->taxTotal)->toBe('0.0000');
})->with(['no tax' => null, 'a zero rate' => '0.0000']);

it('JOD rounds to three places', function () {
    $jod = currency(JOD, 'JOD', 3);
    // 3 × 0.3335 = 1.0005 → 1.001; 1.001 × 16% = 0.16016 → 0.160.
    $totals = calc([item('3', '0.3335')], currency: $jod, rate: '5.2000');

    expect(line($totals))->toBe(['1.0010', '0.1600', '1.1610'])
        // 1.161 × 5.2 = 6.0372 → 6.04 in ILS.
        ->and($totals->baseTotal)->toBe('6.0400');
});

it('USD 100.00 at 3.7055 has base 370.55', function () {
    $totals = calc([item('1', '100.00', '0', null)], currency: currency(USD, 'USD', 2), rate: '3.7055');

    expect($totals->total)->toBe('100.0000')
        ->and($totals->baseTotal)->toBe('370.5500');
});

it('the base currency counts at rate 1', function () {
    $totals = calc([item('1', '100.00')], rate: '3.5000');

    expect($totals->total)->toBe('116.0000')
        ->and($totals->baseTotal)->toBe('116.0000');
});

it('totals are sums of rounded lines', function () {
    // Each line: 0.333 → 0.33, tax 0.0528 → 0.05, total 0.38. Rounding the sums would give 1.00 and 0.16.
    $totals = calc([item('1', '0.333'), item('1', '0.333'), item('1', '0.333')]);

    expect([$totals->subtotal, $totals->taxTotal, $totals->total, $totals->baseTotal])
        ->toBe(['0.9900', '0.1500', '1.1400', '1.1400']);
});

it('half up: 0.005 rounds to 0.01', function () {
    expect(line(calc([item('1', '0.005', '0', null)])))->toBe(['0.0100', '0.0000', '0.0100']);
});

it('half up on the tax: a tax of exactly 0.005 rounds to 0.01', function () {
    // Exclusive 0.25 at 2%: 0.005 → 0.01. Inclusive 0.01 at 100%: 0.01 × 100 / 200 = 0.005 → 0.01, net 0.00.
    expect(line(calc([item('1', '0.25', '0', '2.0000')])))->toBe(['0.2500', '0.0100', '0.2600'])
        ->and(line(calc([item('1', '0.01', '0', '100.0000')], inclusive: true)))->toBe(['0.0000', '0.0100', '0.0100']);
});

it('an inclusive price with a discount splits the net of the discount', function () {
    // 2 × 58.00 − 16.00 = 100.00 gross: tax 13.79, net 86.21.
    $totals = calc([item('2', '58.00', '16.00')], inclusive: true);

    expect(line($totals))->toBe(['86.2100', '13.7900', '100.0000'])
        ->and([$totals->subtotal, $totals->discountTotal, $totals->taxTotal, $totals->total])
        ->toBe(['86.2100', '16.0000', '13.7900', '100.0000']);
});

it('a zero line adds nothing', function () {
    $totals = calc([item('1', '0'), item('3', '333.33')]);

    expect(line($totals, 0))->toBe(['0.0000', '0.0000', '0.0000'])
        ->and([$totals->subtotal, $totals->taxTotal, $totals->total])->toBe(['999.9900', '160.0000', '1159.9900']);
});

it('many lines sum exactly to the sums of their rounded parts', function (bool $inclusive) {
    $items = array_fill(0, 7, item('1', '1.005'));
    $totals = calc($items, inclusive: $inclusive, currency: currency(USD, 'USD', 2), rate: '3.7055');

    // Exclusive: 1.01, tax 0.1616 → 0.16, 1.17. Inclusive: gross 1.01, tax 1.01 × 16 / 116 = 0.1393 → 0.14, net 0.87.
    $one = $inclusive ? ['0.8700', '0.1400', '1.0100'] : ['1.0100', '0.1600', '1.1700'];
    expect(array_map(fn (int $n) => line($totals, $n), range(0, 6)))->toBe(array_fill(0, 7, $one))
        ->and([$totals->subtotal, $totals->taxTotal, $totals->total])->toBe($inclusive
            ? ['6.0900', '0.9800', '7.0700']
            : ['7.0700', '1.1200', '8.1900'])
        // 8.19 × 3.7055 = 30.348045 → 30.35; 7.07 × 3.7055 = 26.197885 → 26.20.
        ->and($totals->baseTotal)->toBe($inclusive ? '26.2000' : '30.3500');
})->with(['exclusive' => false, 'inclusive' => true]);

it('a currency of four places keeps what one of two places rounds', function () {
    $items = [item('3', '0.1234')];
    $four = calc($items, currency: currency(XAU, 'XAU', 4), rate: '1.00000000');
    $two = calc($items, currency: currency(USD, 'USD', 2), rate: '1.00000000');

    // 3 × 0.1234 = 0.3702; tax 0.059232.
    expect(line($four))->toBe(['0.3702', '0.0592', '0.4294'])
        ->and($four->baseTotal)->toBe('0.4300')
        ->and(line($two))->toBe(['0.3700', '0.0600', '0.4300']);
});

it('a quantity with decimals is multiplied in one rounding', function () {
    // 2.5 × 3.333 = 8.3325 → 8.33; 0.5 × 5.35 = 2.675 → 2.68, half up.
    expect(line(calc([item('2.5', '3.333', '0', null)])))->toBe(['8.3300', '0.0000', '8.3300'])
        ->and(line(calc([item('0.5', '5.35', '0', null)])))->toBe(['2.6800', '0.0000', '2.6800']);
});

it('refuses a float', function (array $item) {
    calc([$item]);
})->throws(InvalidAmount::class)->with([
    'float quantity' => [['quantity' => 3.0, 'unit_price' => '1', 'discount_amount' => '0', 'tax_rate' => null]],
    'float price' => [['quantity' => '3', 'unit_price' => 1.5, 'discount_amount' => '0', 'tax_rate' => null]],
    'float rate' => [['quantity' => '3', 'unit_price' => '1', 'discount_amount' => '0', 'tax_rate' => 16.0]],
]);

it('keeps the lines in the order given and makes no query', function () {
    DB::enableQueryLog();
    $totals = calc([item('1', '1'), item('2', '2'), item('3', '3')]);

    expect(array_column($totals->lines, 'line_subtotal'))->toBe(['1.0000', '4.0000', '9.0000'])
        ->and(DB::getQueryLog())->toBe([]);
});

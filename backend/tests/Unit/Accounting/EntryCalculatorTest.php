<?php

namespace Tests\Unit\Accounting\EntryCalculator;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Services\EntryCalculator;
use App\Modules\Accounting\Services\EntryTotals;

/*
| EntryCalculator of PK-05's contract: base amounts as round(amount × rate) to the base currency's
| places, half up (conventions C2); rate 1 for a base-currency line (V-08); totals and difference
| before the rounding line, balanced after it; a rounding line only for a foreign entry whose sides
| differ by 0.05 or less (R-01). No database: the currencies are built in memory.
*/

const ILS = 1;
const USD = 2;
const JOD = 3;
const ROUNDING = 5302;

function currency(int $id, string $code, int $places): Currency
{
    return (new Currency)->forceFill(['id' => $id, 'code' => $code, 'decimal_places' => $places, 'is_base' => true]);
}

/** @return array{currency_id: int, exchange_rate: string|null, debit: string, credit: string} */
function line(int $currency, ?string $rate, string $debit = '0', string $credit = '0'): array
{
    return ['currency_id' => $currency, 'exchange_rate' => $rate, 'debit' => $debit, 'credit' => $credit];
}

/** @param  list<array{currency_id: int|string, exchange_rate: string|null, debit: string, credit: string}>  $lines */
function calc(array $lines, ?Currency $base = null): EntryTotals
{
    return (new EntryCalculator)->calculate($lines, $base ?? currency(ILS, 'ILS', 2), ROUNDING);
}

it('USD 100.00 at 3.70 is 370.00', function () {
    $totals = calc([line(USD, '3.70', debit: '100.00'), line(ILS, null, credit: '370.00')]);

    expect($totals->lines)->toBe([
        ['base_debit' => '370.0000', 'base_credit' => '0.0000'],
        ['base_debit' => '0.0000', 'base_credit' => '370.0000'],
    ])
        ->and($totals->totalDebit)->toBe('370.0000')
        ->and($totals->totalCredit)->toBe('370.0000')
        ->and($totals->difference)->toBe('0.0000')
        ->and($totals->roundingLine)->toBeNull()
        ->and($totals->balanced)->toBeTrue();
});

it('three USD credits at 3.7055 give 370.54 and a rounding credit of 0.01', function () {
    $totals = calc([
        line(USD, '3.7055', debit: '100.00'),
        line(USD, '3.7055', credit: '33.33'),
        line(USD, '3.7055', credit: '33.33'),
        line(USD, '3.7055', credit: '33.34'),
    ]);

    expect(array_column($totals->lines, 'base_credit'))->toBe(['0.0000', '123.5000', '123.5000', '123.5400'])
        ->and($totals->totalDebit)->toBe('370.5500')
        ->and($totals->totalCredit)->toBe('370.5400')
        ->and($totals->difference)->toBe('0.0100')
        ->and($totals->roundingLine)->toBe(['account_id' => ROUNDING, 'base_debit' => '0.0000', 'base_credit' => '0.0100'])
        ->and($totals->balanced)->toBeTrue();
});

it('0.05 is rounding and 0.06 is not', function () {
    $credit = calc([line(USD, '3.70', debit: '100.00'), line(ILS, null, credit: '369.95')]);
    $debit = calc([line(USD, '3.70', credit: '100.00'), line(ILS, null, debit: '369.95')]);
    $refused = calc([line(USD, '3.70', debit: '100.00'), line(ILS, null, credit: '369.94')]);

    expect($credit->roundingLine)->toBe(['account_id' => ROUNDING, 'base_debit' => '0.0000', 'base_credit' => '0.0500'])
        ->and($credit->balanced)->toBeTrue()
        ->and($debit->difference)->toBe('-0.0500')
        ->and($debit->roundingLine)->toBe(['account_id' => ROUNDING, 'base_debit' => '0.0500', 'base_credit' => '0.0000'])
        ->and($debit->balanced)->toBeTrue()
        ->and($refused->difference)->toBe('0.0600')
        ->and($refused->roundingLine)->toBeNull()
        ->and($refused->balanced)->toBeFalse();
});

it('all-ILS lines never get a rounding line', function () {
    $totals = calc([line(ILS, null, debit: '100.00'), line(ILS, '1', credit: '99.99')]);

    expect($totals->difference)->toBe('0.0100')
        ->and($totals->roundingLine)->toBeNull()
        ->and($totals->balanced)->toBeFalse();
});

it('an ILS line at rate 2 counts at rate 1', function () {
    $totals = calc([line(ILS, '2', debit: '100.00'), line(ILS, '0.5', credit: '100.00')]);

    expect($totals->lines)->toBe([
        ['base_debit' => '100.0000', 'base_credit' => '0.0000'],
        ['base_debit' => '0.0000', 'base_credit' => '100.0000'],
    ])->and($totals->balanced)->toBeTrue();
});

it('a base currency id sent as a string is still the base currency', function () {
    $totals = calc([
        ['currency_id' => (string) ILS, 'exchange_rate' => '2', 'debit' => '100.00', 'credit' => '0'],
        line(ILS, null, credit: '99.99'),
    ]);

    expect($totals->lines[0]['base_debit'])->toBe('100.0000')
        ->and($totals->roundingLine)->toBeNull()
        ->and($totals->balanced)->toBeFalse();
});

it('JOD base rounds to three places', function () {
    $totals = calc([line(USD, '0.709', debit: '10.01'), line(JOD, null, credit: '7.097')], currency(JOD, 'JOD', 3));

    expect($totals->lines[0]['base_debit'])->toBe('7.0970')
        ->and(calc([line(USD, '0.7095', debit: '10.01')], currency(JOD, 'JOD', 3))->lines[0]['base_debit'])->toBe('7.1020')
        ->and($totals->balanced)->toBeTrue();
});

it('"0.1" three times totals "0.3000"', function () {
    $totals = calc([line(ILS, null, debit: '0.1'), line(ILS, null, debit: '0.1'), line(ILS, null, debit: '0.1'), line(ILS, null, credit: '0.3')]);

    expect($totals->totalDebit)->toBe('0.3000')
        ->and($totals->difference)->toBe('0.0000')
        ->and($totals->balanced)->toBeTrue();
});

it('half up: 0.005 rounds to 0.01', function () {
    expect(calc([line(USD, '0.005', debit: '1.00')])->lines[0]['base_debit'])->toBe('0.0100')
        ->and(calc([line(USD, '0.0049', debit: '1.00')])->lines[0]['base_debit'])->toBe('0.0000');
});

it('the difference is before the rounding line and balanced after it', function () {
    $totals = calc([line(USD, '3.70', debit: '100.00'), line(ILS, null, credit: '369.99')]);

    expect($totals->totalDebit)->toBe('370.0000')
        ->and($totals->totalCredit)->toBe('369.9900')
        ->and($totals->difference)->toBe('0.0100')
        ->and($totals->roundingLine)->toBe(['account_id' => ROUNDING, 'base_debit' => '0.0000', 'base_credit' => '0.0100'])
        ->and($totals->balanced)->toBeTrue()
        ->and(calc([line(USD, '3.70', debit: '100.00'), line(ILS, null, credit: '370.00')])->roundingLine)->toBeNull();
});

// One target per expectation: Pest's array form of expect() let a violation through.
foreach ([EntryCalculator::class, EntryTotals::class] as $class) {
    it(class_basename($class).' makes no database call', function () use ($class) {
        expect($class)->not->toUse(['Illuminate\\Database', 'Illuminate\\Support\\Facades\\DB', 'Illuminate\\Support\\Facades\\Schema']);
    });
}

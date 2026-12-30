<?php

namespace Tests\Unit\Accounting\EntryCalculator;

use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Services\EntryCalculator;
use App\Modules\Accounting\Services\EntryTotals;
use App\Support\InvalidAmount;
use App\Support\Money;

/*
| EntryCalculator of PK-05's contract: base amounts as round(amount × rate) to the base currency's
| places, half up (conventions C2); rate 1 for a base-currency line (V-08); totals and difference
| before the rounding line, balanced after it; a rounding line only for a foreign entry whose sides
| differ by no more than the entry's limit (R-01): 0.05, and for an invoice or a return half of the base
| currency's smallest unit a line when that is more (decision 167). No database: the currencies are built in memory.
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
function calc(array $lines, ?Currency $base = null, JournalEntryType $type = JournalEntryType::Manual): EntryTotals
{
    return (new EntryCalculator)->calculate($lines, $base ?? currency(ILS, 'ILS', 2), ROUNDING, $type);
}

/**
 * Whether an entry of $type with $count lines whose base sides are $apart apart is balanced: 1,000.00 USD at rate 1 on
 * the debit, base-currency credits of 1.00, and what is left less $apart on the last line.
 */
function passes(JournalEntryType $type, int $count, string $apart, int $places = 2): bool
{
    $lines = [line(USD, '1', debit: '1000.00'), ...array_fill(0, $count - 2, line(ILS, null, credit: '1.00')),
        line(ILS, null, credit: Money::sub((string) (1000 - ($count - 2)), $apart))];
    $totals = calc($lines, currency(ILS, 'ILS', $places), $type);

    expect($totals->lines)->toHaveCount($count)->and($totals->difference)->toBe(Money::format($apart))
        ->and($totals->roundingLine)->toBe($totals->balanced ? ['account_id' => ROUNDING, 'base_debit' => '0.0000', 'base_credit' => Money::format($apart)] : null);

    return $totals->balanced;
}

/** @return array<string, array{JournalEntryType}> the four types an invoice or a return posts */
function invoiceTypes(): array
{
    return ['sales invoice' => [JournalEntryType::SalesInvoice], 'purchase invoice' => [JournalEntryType::PurchaseInvoice],
        'sales return' => [JournalEntryType::SalesReturn], 'purchase return' => [JournalEntryType::PurchaseReturn]];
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

it('the limit of an invoice or a return is half an agora a line, never less than 0.05', function (JournalEntryType $type) {
    // [lines, the largest difference that is rounding, the next one]: 10 lines give 0.05 themselves, 11 give 0.055.
    foreach ([[2, '0.05', '0.06'], [10, '0.05', '0.06'], [11, '0.05', '0.06'], [12, '0.06', '0.07'], [20, '0.10', '0.11'], [251, '1.25', '1.26']] as [$count, $most, $over]) {
        expect([$count, passes($type, $count, $most), passes($type, $count, $over)])->toBe([$count, true, false]);
    }
})->with(invoiceTypes());

it('every other entry keeps 0.05 whatever its lines', function (JournalEntryType $type) {
    expect(passes($type, 20, '0.05'))->toBeTrue()->and(passes($type, 20, '0.06'))->toBeFalse()->and(passes($type, 251, '0.06'))->toBeFalse();
})->with(array_filter(JournalEntryType::cases(), fn (JournalEntryType $type) => ! in_array([$type], invoiceTypes(), true)));

it('a base currency of three places counts 0.0005 a line', function () {
    $invoice = JournalEntryType::SalesInvoice;

    expect(passes($invoice, 20, '0.050', 3))->toBeTrue()->and(passes($invoice, 20, '0.051', 3))->toBeFalse()
        ->and(passes($invoice, 120, '0.060', 3))->toBeTrue()->and(passes($invoice, 120, '0.061', 3))->toBeFalse()
        ->and(passes(JournalEntryType::Manual, 120, '0.051', 3))->toBeFalse();
});

it('an invoice in the base currency gets no rounding line, however long', function () {
    $totals = calc([line(ILS, null, debit: '20.00'), ...array_fill(0, 19, line(ILS, null, credit: '1.00')), line(ILS, null, credit: '0.99')], type: JournalEntryType::SalesInvoice);

    expect($totals->difference)->toBe('0.0100')->and($totals->roundingLine)->toBeNull()->and($totals->balanced)->toBeFalse();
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

it('refuses a float rate, a float amount and a foreign line without a rate', function (mixed $line) {
    (new EntryCalculator)->calculate([$line], currency(ILS, 'ILS', 2), ROUNDING, JournalEntryType::Manual);
})->throws(InvalidAmount::class)->with([
    'float rate' => [['currency_id' => USD, 'exchange_rate' => 3.7055, 'debit' => '1.00', 'credit' => '0']],
    'float amount' => [['currency_id' => ILS, 'exchange_rate' => null, 'debit' => 1.5, 'credit' => '0']],
    'no rate' => [['currency_id' => USD, 'exchange_rate' => null, 'debit' => '1.00', 'credit' => '0']],
]);

// One target per expectation (Pest's array form of expect() let a violation through); toOnlyUse also
// keeps out every model and query class but the Currency it is given (decision 101).
it('EntryCalculator makes no database call', function () {
    expect(EntryCalculator::class)->toOnlyUse([Currency::class, JournalEntryType::class, Money::class, InvalidAmount::class, EntryTotals::class]);
});

it('EntryTotals makes no database call', function () {
    expect(EntryTotals::class)->toUseNothing();
});

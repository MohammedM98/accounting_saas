<?php

use App\Support\InvalidAmount;
use App\Support\Money;

it('R-09 adds 0.1 three times to exactly 0.3000', function () {
    expect(Money::add('0.1', '0.1', '0.1'))->toBe('0.3000')
        ->and(Money::add('0.1', '0.2'))->toBe('0.3000')
        ->and(Money::sub('0.3', '0.1'))->toBe('0.2000')
        ->and(Money::sub('1', '1.0001'))->toBe('-0.0001');
});

it('rounds half up away from zero for 2 and 3 places', function () {
    expect(Money::round('2.675', 2))->toBe('2.6800')
        ->and(Money::round('1.0005', 3))->toBe('1.0010')
        ->and(Money::round('-1.005', 2))->toBe('-1.0100')
        ->and(Money::round('2.674', 2))->toBe('2.6700')
        ->and(Money::round('-2.674', 2))->toBe('-2.6700')
        ->and(Money::round('-0.004', 2))->toBe('0.0000')
        ->and(Money::round('99.5', 0))->toBe('100.0000');
});

it('divides at scale 4', function () {
    expect(Money::div('10', '3'))->toBe('3.3333')
        ->and(Money::div('2', '3'))->toBe('0.6667')
        ->and(Money::div('-2', '3'))->toBe('-0.6667');
});

it('multiplies an amount by a rate of eight places in one rounding', function () {
    expect(Money::mul('100', '3.65123456'))->toBe('365.1235')
        ->and(Money::mul('-2.5', '0.16'))->toBe('-0.4000')
        // 1.0049 × 1.00005 = 1.004950245: one rounding to 2 places gives 1.00, two roundings would give 1.01.
        ->and(Money::mul('1.0049', '1.00005', 2))->toBe('1.0000');
});

it('compares and detects zero', function () {
    expect(Money::compare('1.5', '1.5000'))->toBe(0)
        ->and(Money::compare('1.5', '1.4999'))->toBe(1)
        ->and(Money::compare('-1', '0'))->toBe(-1)
        ->and(Money::isZero('0.0000'))->toBeTrue()
        ->and(Money::isZero('-0'))->toBeTrue()
        ->and(Money::isZero('0.0001'))->toBeFalse()
        ->and(Money::negate('12.5'))->toBe('-12.5000')
        ->and(Money::negate('-12.5'))->toBe('12.5000')
        ->and(Money::negate('0'))->toBe('0.0000');
});

it('refuses a float, an exponent and five decimals', function (mixed $bad) {
    expect(fn () => Money::add('1', $bad))->toThrow(InvalidAmount::class)
        ->and(fn () => Money::format($bad))->toThrow(InvalidAmount::class)
        ->and(fn () => Money::round($bad, 2))->toThrow(InvalidAmount::class)
        ->and(fn () => Money::compare($bad, '1'))->toThrow(InvalidAmount::class);
})->with([
    'float' => 0.1,
    'int' => 1,
    'exponent' => '1e3',
    'five decimals' => '10.12345',
    'empty' => '',
    'spaces' => ' 1',
    'plus sign' => '+1',
    'bare point' => '.5',
    'thousands' => '1,000',
    'null' => null,
    '15 digits' => '123456789012345',
]);

it('refuses a result past decimal(18,4) and a division by zero', function () {
    expect(fn () => Money::add('99999999999999.9999', '0.0001'))->toThrow(InvalidAmount::class)
        ->and(fn () => Money::mul('99999999999999', '10'))->toThrow(InvalidAmount::class)
        ->and(fn () => Money::div('10', '0'))->toThrow(InvalidAmount::class)
        ->and(fn () => Money::div('10', '-0.00000000'))->toThrow(InvalidAmount::class)
        ->and(Money::sub('-99999999999999.9998', '0.0001'))->toBe('-99999999999999.9999');
});

it('refuses a factor with more than eight decimals and places out of 0 to 4', function () {
    expect(fn () => Money::mul('1', '1.123456789'))->toThrow(InvalidAmount::class)
        ->and(fn () => Money::div('1', '1e3'))->toThrow(InvalidAmount::class)
        ->and(fn () => Money::round('1', 5))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Money::round('1', -1))->toThrow(InvalidArgumentException::class);
});

it('formats with four decimals', function () {
    expect(Money::format('1234.5'))->toBe('1234.5000')
        ->and(Money::format('-30.25'))->toBe('-30.2500')
        ->and(Money::format('0'))->toBe('0.0000')
        ->and(Money::format('-0.0000'))->toBe('0.0000')
        ->and(Money::format('99999999999999.9999'))->toBe('99999999999999.9999');
});

it('takes an amount times a fraction in one rounding', function () {
    // 100 × 16 / 116 = 13.7931…; 0.01 × 100 / 200 is exactly half a cent, half up away from zero.
    expect(Money::share('100', '16', '116', 2))->toBe('13.7900')
        ->and(Money::share('0.01', '100', '200', 2))->toBe('0.0100')
        ->and(Money::share('-0.01', '100', '200', 2))->toBe('-0.0100')
        ->and(Money::share('1.6', '1', '3', 4))->toBe('0.5333')
        // 0.5 × 0.9999 / 100 = 0.0049995 → 0.00; mul to four places first (0.5000) then / 100 would give 0.01.
        ->and(Money::share('0.5', '0.9999', '100', 2))->toBe('0.0000')
        ->and(fn () => Money::share('1', '1', '0', 2))->toThrow(InvalidAmount::class)
        ->and(fn () => Money::share('1', '1.123456789', '3', 2))->toThrow(InvalidAmount::class);
});

<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * The one place that calculates money (R-09, conventions C2): numeric strings in and out,
 * bcmath at scale 4 for amounts and 8 for rates, half up away from zero. Every amount in
 * and out fits decimal(18,4): at most 14 digits before the point.
 *
 * Parameters are typed `mixed` on purpose: a float from a caller without strict types would
 * otherwise be turned into a string silently; here it is refused with InvalidAmount.
 */
final class Money
{
    /** An amount that fits decimal(18,4); the Amount rule uses the same pattern. */
    public const AMOUNT = '/^-?\d{1,14}(\.\d{1,4})?$/D';

    private const FACTOR = '/^-?\d{1,14}(\.\d{1,8})?$/D';

    /**
     * @param  string  $amount
     * @param  string  ...$more
     */
    public static function add(mixed $amount, mixed ...$more): string
    {
        $sum = self::amount($amount);
        foreach ($more as $next) {
            $sum = bcadd($sum, self::amount($next), 4);
        }

        return self::out($sum);
    }

    /**
     * @param  string  $amount
     * @param  string  $subtrahend
     */
    public static function sub(mixed $amount, mixed $subtrahend): string
    {
        return self::out(bcsub(self::amount($amount), self::amount($subtrahend), 4));
    }

    /**
     * An amount times a rate, quantity or percentage of up to eight decimals, rounded once
     * to $places (so a base amount is `mul($amount, $rate, 2)`, never two roundings).
     *
     * @param  string  $amount
     * @param  string  $factor
     */
    public static function mul(mixed $amount, mixed $factor, int $places = 4): string
    {
        return self::roundExact(bcmul(self::amount($amount), self::factor($factor), 12), self::places($places));
    }

    /**
     * @param  string  $amount
     * @param  string  $divisor
     */
    public static function div(mixed $amount, mixed $divisor, int $places = 4): string
    {
        $divisor = self::factor($divisor);
        if (bccomp($divisor, '0', 8) === 0) {
            throw new InvalidAmount('Money cannot divide by zero.');
        }

        return self::roundExact(bcdiv(self::amount($amount), $divisor, 13), self::places($places));
    }

    /**
     * An amount times numerator / denominator, rounded once to $places: an inclusive price's tax
     * `round(gross × rate / (100 + rate))` or a share, with no rounding between the two steps.
     * The product is exact (4 + 8 decimals); truncating the quotient at 13 decimals never moves
     * it across a half at 4 places or fewer.
     *
     * @param  string  $amount
     * @param  string  $numerator
     * @param  string  $denominator
     */
    public static function share(mixed $amount, mixed $numerator, mixed $denominator, int $places = 4): string
    {
        $denominator = self::factor($denominator);
        if (bccomp($denominator, '0', 8) === 0) {
            throw new InvalidAmount('Money cannot divide by zero.');
        }

        return self::roundExact(bcdiv(bcmul(self::amount($amount), self::factor($numerator), 12), $denominator, 13), self::places($places));
    }

    /**
     * @param  string  $a
     * @param  string  $b
     * @return -1|0|1
     */
    public static function compare(mixed $a, mixed $b): int
    {
        return bccomp(self::amount($a), self::amount($b), 4);
    }

    /** @param  string  $amount */
    public static function isZero(mixed $amount): bool
    {
        return bccomp(self::amount($amount), '0', 4) === 0;
    }

    /** @param  string  $amount */
    public static function negate(mixed $amount): string
    {
        return self::out(bcsub('0', self::amount($amount), 4));
    }

    /** @param  string  $amount */
    public static function round(mixed $amount, int $places): string
    {
        return self::roundExact(self::amount($amount), self::places($places));
    }

    /** @param  string  $amount */
    public static function format(mixed $amount): string
    {
        return self::out(self::amount($amount));
    }

    /** @return numeric-string */
    private static function amount(mixed $value): string
    {
        if (! is_string($value) || ! is_numeric($value) || preg_match(self::AMOUNT, $value) !== 1) {
            throw InvalidAmount::of($value);
        }

        return $value;
    }

    /** @return numeric-string */
    private static function factor(mixed $value): string
    {
        if (! is_string($value) || ! is_numeric($value) || preg_match(self::FACTOR, $value) !== 1) {
            throw InvalidAmount::of($value);
        }

        return $value;
    }

    private static function places(int $places): int
    {
        if ($places < 0 || $places > 4) {
            throw new InvalidArgumentException("Money rounds to 0 to 4 places, not {$places}.");
        }

        return $places;
    }

    /**
     * Half up away from zero: move half a unit away from zero, then cut (bcmath cuts toward zero).
     *
     * @param  numeric-string  $value
     */
    private static function roundExact(string $value, int $places): string
    {
        $half = match ($places) {
            0 => '0.5',
            1 => '0.05',
            2 => '0.005',
            3 => '0.0005',
            default => '0.00005',
        };
        $moved = str_starts_with($value, '-') ? bcsub($value, $half, $places + 1) : bcadd($value, $half, $places + 1);

        return self::out(bcadd($moved, '0', $places));
    }

    /**
     * Four decimals, never "-0.0000", and never past decimal(18,4).
     *
     * @param  numeric-string  $value
     */
    private static function out(string $value): string
    {
        $value = bcadd($value, '0', 4);

        return $value === '-0.0000' ? '0.0000' : self::amount($value);
    }
}

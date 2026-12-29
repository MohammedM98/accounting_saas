<?php

namespace App\Support;

use App\Modules\Accounting\Models\Currency;

/**
 * An amount in Arabic words for print (owner's decision 41; docs/packages/PK-07.md section 1): «فقط ألف وستمئة واثنان
 * وثمانون شيكلاً لا غير» for 1682.0000 ILS. The amount is rounded half up to its currency's places, the integer part
 * read with the unit and the fraction digits read as a whole number of the sub-unit. ILS, USD and JOD have their words
 * in lang/ar/amount_words.php; another currency of the company takes its Arabic name and the fraction as digits, 05/100.
 * Digits are read from the string, never as a number that could lose one (R-09).
 */
final class AmountInWords
{
    /** @param  string  $amount  zero or more; a float or a negative amount is InvalidAmount */
    public static function ar(mixed $amount, string $currencyCode): string
    {
        if (Money::compare($amount, '0') < 0) {
            throw InvalidAmount::of($amount);
        }
        /** @var array{places: int, unit: array<string, string>, sub: array<string, string>}|null $words */
        $words = self::text('currencies')[$currencyCode] ?? null;
        $currency = $words === null ? Currency::query()->where('code', $currencyCode)->firstOrFail(['name_ar', 'decimal_places']) : null;
        $places = $words['places'] ?? $currency->decimal_places ?? 0;

        [$units, $fraction] = explode('.', Money::round($amount, $places));
        $units = ltrim($units, '0');
        $fraction = substr($fraction, 0, $places);
        $hasFraction = trim($fraction, '0') !== '';

        if ($words === null) {
            $parts = [($units === '' ? self::text('zero') : self::number($units, 'm', true)).' '.$currency?->name_ar,
                $hasFraction ? $fraction.'/1'.str_repeat('0', $places) : ''];
        } else {
            $parts = [$units !== '' || $hasFraction ? self::counted($units, $words['unit']) : self::text('zero').' '.$words['unit']['hundred'],
                self::counted(ltrim($fraction, '0'), $words['sub'])];
        }

        return str_replace(':words', implode(self::text('and'), array_filter($parts)), self::text('frame'));
    }

    /**
     * $digits of $noun: «شيكل واحد», «شيكلان», «ثلاثة شواكل», «أحد عشر شيكلاً», «مئة شيكل», «مئة وشيكل واحد»; '' for none.
     *
     * @param  string  $digits  a whole number without leading zeros, '' for zero
     * @param  array<string, string>  $noun
     */
    private static function counted(string $digits, array $noun): string
    {
        if ($digits === '') {
            return '';
        }
        $rest = (int) substr($digits, -2);
        if ($rest !== 1 && $rest !== 2) {
            return self::number($digits, $noun['gender'], $rest === 0).' '.$noun[self::form($rest)];
        }
        // One and two are the noun's own forms, after the hundreds.
        $hundreds = strlen($digits) > 2 ? self::number(substr($digits, 0, -2).'00', $noun['gender'], false).self::text('and') : '';

        return $hundreds.$noun[self::form($rest)];
    }

    /**
     * The number $digits in words, counting a noun of $gender; $annexed when the noun follows a whole hundred, thousand or
     * million directly, which drops the nun of a dual («مئتا شيكل») and the tanween of «ألفاً».
     */
    private static function number(string $digits, string $gender, bool $annexed): string
    {
        /** @var array<int, array<string, string>> $scales */
        $scales = self::text('scales');
        $groups = array_map(intval(...), array_map(strrev(...), str_split(strrev($digits), 3))); // the lowest three digits first
        $lowest = array_key_first(array_filter($groups));

        $parts = [];
        foreach (array_reverse(array_filter($groups), true) as $power => $group) {
            $last = $annexed && $power === $lowest;
            $scale = $scales[$power] ?? null;
            $parts[] = match (true) {
                $scale === null => self::below1000($group, $gender, $last),
                $group === 1 => $scale['one'],
                $group === 2 => $scale[$last ? 'two_of' : 'two'],
                // «مئة وواحد ألف»: «مئة وألف» would read as 1,100.
                default => self::below1000($group, 'm', $group % 100 === 0).' '
                    .$scale[$last && $group % 100 > 10 || in_array($group % 100, [1, 2], true) ? 'hundred' : self::form($group % 100)],
            };
        }

        return implode(self::text('and'), $parts);
    }

    /** 1 to 999 in words. */
    private static function below1000(int $number, string $gender, bool $annexed): string
    {
        $rest = $number % 100;
        $ones = self::text('ones')[$gender];
        $hundred = intdiv($number, 100);
        $parts = [$hundred === 2 && $rest === 0 && $annexed ? self::text('two_hundred_of') : (self::text('hundreds')[$hundred] ?? '')];
        if ($rest > 0 && $rest < 20) {
            $parts[] = $ones[$rest];
        } elseif ($rest > 0) {
            $one = $rest % 10;
            $parts[] = $one === 8 ? self::text('eight_and')[$gender] : ($ones[$one] ?? '');
            $parts[] = self::text('tens')[intdiv($rest, 10)];
        }

        return implode(self::text('and'), array_filter($parts));
    }

    /** The form a noun takes after a number that ends in $rest (its last two digits). */
    private static function form(int $rest): string
    {
        return match (true) {
            $rest === 0 => 'hundred',
            $rest === 1 => 'one',
            $rest === 2 => 'two',
            $rest <= 10 => 'few',
            default => 'many',
        };
    }

    /** A line of lang/ar/amount_words.php, Arabic whatever the locale. */
    private static function text(string $key): mixed
    {
        return __("amount_words.{$key}", [], 'ar');
    }
}

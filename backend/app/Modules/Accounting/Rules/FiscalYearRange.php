<?php

namespace App\Modules\Accounting\Rules;

use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * V-05 on end_date: the year starts on the first day of a month, ends on the last day of a month
 * after its start, and lasts 1 to 12 months. Answers fiscal_year_invalid_range. The overlap with
 * another year is FiscalYearService's, under the company's lock.
 */
final class FiscalYearRange implements ValidationRule
{
    public const CODE = 'fiscal_year_invalid_range';

    public function __construct(private readonly mixed $startDate) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $start = self::date($this->startDate);
        $end = self::date($value);
        if ($start === null || $end === null) {
            return; // start_date and end_date answer their own format errors
        }
        $months = ((int) $end->format('Y') - (int) $start->format('Y')) * 12 + (int) $end->format('n') - (int) $start->format('n') + 1;
        if ($start->format('j') !== '1' || $end->format('j') !== $end->format('t') || $months < 1 || $months > 12) {
            $fail('errors.'.self::CODE)->translate();
        }
    }

    private static function date(mixed $value): ?DateTimeImmutable
    {
        $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }
}

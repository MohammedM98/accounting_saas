<?php

namespace App\Modules\Accounting\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * V-08, the rate itself: a string of up to ten digits and eight decimals (the column is
 * decimal(18,8), conventions C2), above zero. Never a JSON number, which PHP would read as a float
 * (R-09). Answers rate_invalid (ApiException::fromValidation reads CODE).
 */
final class RateValue implements ValidationRule
{
    public const CODE = 'rate_invalid';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match('/^\d{1,10}(\.\d{1,8})?\z/', $value) !== 1 || preg_match('/[1-9]/', $value) !== 1) {
            $fail('errors.'.self::CODE)->translate();
        }
    }
}

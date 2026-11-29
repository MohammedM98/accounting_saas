<?php

namespace App\Support\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** An amount sent as a string: up to 14 digits and 4 decimals (R-09). */
final class Amount implements ValidationRule
{
    public const CODE = 'invalid_amount';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match('/^-?\d{1,14}(\.\d{1,4})?$/D', $value) !== 1) {
            $fail('errors.'.self::CODE)->translate();
        }
    }
}

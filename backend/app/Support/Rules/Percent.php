<?php

namespace App\Support\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A percent sent as a string: 0 to 100 with up to four places (decimal(7,4), conventions). Its code
 * is V-18's, the only percent so far; a later percent with its own code extends this rule.
 */
class Percent implements ValidationRule
{
    public const CODE = 'tax_rate_invalid';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! is_numeric($value) || preg_match('/^\d{1,3}(\.\d{1,4})?$/D', $value) !== 1 || bccomp($value, '100', 4) > 0) {
            $fail('errors.'.static::CODE)->translate();
        }
    }
}

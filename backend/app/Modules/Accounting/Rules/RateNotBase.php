<?php

namespace App\Modules\Accounting\Rules;

use App\Modules\Accounting\Models\Currency;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * V-08: no rate is stored for the company's base currency, which always counts at rate 1. Answers
 * rate_invalid on currency_id; ExchangeRateService checks it again under the currency's row lock.
 */
final class RateNotBase implements ValidationRule
{
    public const CODE = 'rate_invalid';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (Currency::query()->whereKey($value)->where('is_base', true)->exists()) {
            $fail('errors.'.self::CODE)->translate();
        }
    }
}

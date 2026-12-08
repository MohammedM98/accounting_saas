<?php

namespace App\Modules\Accounting\Rules;

use App\Modules\Accounting\Models\ExchangeRate;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * V-08: one rate per currency and date in the company; $ignore is the rate being edited. Answers
 * rate_date_taken; the unique key (tenant_id, currency_id, rate_date) refuses two saves at once, and
 * ExchangeRateService answers it the same way.
 */
final class RateDateFree implements ValidationRule
{
    public const CODE = 'rate_date_taken';

    public function __construct(private readonly mixed $currencyId, private readonly ?int $ignore = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_int($this->currencyId) && ! (is_string($this->currencyId) && ctype_digit($this->currencyId))) {
            return; // currency_id answers its own error
        }
        if (ExchangeRate::query()->where('currency_id', $this->currencyId)->where('rate_date', $value)
            ->when($this->ignore, fn ($q, int $id) => $q->whereKeyNot($id))->exists()) {
            $fail('errors.'.self::CODE)->translate();
        }
    }
}

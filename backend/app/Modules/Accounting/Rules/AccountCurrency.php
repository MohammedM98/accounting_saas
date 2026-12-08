<?php

namespace App\Modules\Accounting\Rules;

use App\Modules\Accounting\Enums\AccountType;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * V-03, the Form Request part: only an asset or liability account is limited to one currency, so the
 * year close can run in the base currency (rules section 7, point 6).
 */
final class AccountCurrency implements ValidationRule
{
    public const CODE = 'account_currency_not_allowed';

    public function __construct(private readonly mixed $type) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! in_array($this->type, [AccountType::Asset->value, AccountType::Liability->value], true)) {
            $fail('errors.'.self::CODE)->translate();
        }
    }
}

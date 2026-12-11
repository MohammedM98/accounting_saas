<?php

namespace App\Modules\Accounting\Rules;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Models\Account;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * V-18, the account part: the sales account of a tax is a final active liability account, the
 * purchase account a final active asset account. Runs after the company-scoped exists rule, so an id
 * of another company is validation_failed, never this code.
 */
final class TaxAccount implements ValidationRule
{
    public const CODE = 'tax_account_invalid';

    public function __construct(private readonly AccountType $type) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::accepts(Account::query()->whereKey($value)->first(), $this->type)) {
            $fail('errors.'.self::CODE)->translate();
        }
    }

    /** A final active account of $type; TaxService asks again under a lock of the account. */
    public static function accepts(?Account $account, AccountType $type): bool
    {
        return $account instanceof Account && ! $account->is_group && $account->is_active && $account->type === $type;
    }
}

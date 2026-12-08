<?php

namespace App\Modules\Accounting\Rules;

use App\Modules\Accounting\Models\Account;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * V-01: no other account of the current company holds the code; $ignore is the account being edited.
 * Answers account_code_taken (ApiException::fromValidation reads CODE); the unique key
 * (tenant_id, code) refuses two saves at once, and AccountService answers it the same way.
 */
final class AccountCodeFree implements ValidationRule
{
    public const CODE = 'account_code_taken';

    public function __construct(private readonly ?int $ignore) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (Account::query()->where('code', $value)->when($this->ignore, fn ($q, int $id) => $q->whereKeyNot($id))->exists()) {
            $fail('errors.'.self::CODE)->translate();
        }
    }
}

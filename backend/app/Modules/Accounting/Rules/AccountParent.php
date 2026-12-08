<?php

namespace App\Modules\Accounting\Rules;

use App\Modules\Accounting\Models\Account;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * V-02, the Form Request part: the parent is a group account of the type sent. It runs after the
 * company-scoped exists rule (bail), so an id of another company answers validation_failed (R-08).
 * The loop check (the account itself or one of its descendants) is AccountService's.
 */
final class AccountParent implements ValidationRule
{
    public const CODE = 'invalid_parent';

    public function __construct(private readonly mixed $type) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $parent = Account::query()->find($value);
        if (! $parent instanceof Account || ! $parent->is_group || $parent->type->value !== $this->type) {
            $fail('errors.'.self::CODE)->translate();
        }
    }
}

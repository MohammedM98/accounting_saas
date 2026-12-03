<?php

namespace App\Support\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * A user's email is unique across the platform (V-32), so this is the one unique rule that does not
 * name the company (SB-03, PK-01 point 10). It reads users through Laravel's presence verifier,
 * never a User query, in lower case as the email is stored; a failure answers email_taken. $ignore
 * is the id of the user being edited, whose own email is no conflict.
 */
final class UniqueEmail implements ValidationRule
{
    public const CODE = 'email_taken';

    public function __construct(private readonly ?int $ignore = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && Validator::make(['email' => Str::lower($value)], ['email' => Rule::unique('users', 'email')->ignore($this->ignore)])->fails()) {
            $fail('errors.'.self::CODE)->translate();
        }
    }
}

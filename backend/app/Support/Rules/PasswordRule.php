<?php

namespace App\Support\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * The one password rule (SB-07): at least 10 characters with letters and numbers, at most 72 bytes
 * (bcrypt reads no more and drops the rest silently; decision 48), and not a known breached password
 * in production. Every place that sets a password uses it; a failure answers password_weak
 * (ApiException::fromValidation reads CODE), the one over 72 bytes with its own message on the field.
 */
final class PasswordRule implements ValidationRule
{
    public const CODE = 'password_weak';

    public const MAX_BYTES = 72;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $rule = Password::min(10)->letters()->numbers();
        if (app()->isProduction()) {
            $rule->uncompromised();
        }

        if (is_string($value) && strlen($value) > self::MAX_BYTES) {
            $fail('errors.password_too_long')->translate();

            return;
        }
        if (! is_string($value) || Validator::make(['password' => $value], ['password' => $rule])->fails()) {
            $fail('errors.'.self::CODE)->translate();
        }
    }
}

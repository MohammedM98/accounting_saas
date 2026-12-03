<?php

namespace App\Support\Rules;

use App\Modules\Core\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Hash;

/**
 * The signed-in user's current password, asked before a change to their own account security
 * (S1-07: new recovery codes, turning two-factor off, and the password change of PK-02-P3-05). A
 * wrong one answers invalid_credentials on the field (ApiException::fromValidation reads CODE).
 */
final class CurrentPassword implements ValidationRule
{
    public const CODE = 'invalid_credentials';

    public function __construct(private readonly ?User $user) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $this->user === null || ! Hash::check($value, $this->user->getAuthPassword())) {
            $fail('errors.'.self::CODE)->translate();
        }
    }
}

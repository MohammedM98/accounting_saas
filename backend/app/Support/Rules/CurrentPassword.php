<?php

namespace App\Support\Rules;

use App\Modules\Core\Models\User;
use App\Modules\Core\Services\SignInService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The signed-in user's current password, asked before a change to their own account security
 * (S1-07: turning two-factor on or off, new recovery codes, and the password change of
 * PK-02-P3-05). A wrong one answers invalid_credentials on the field (ApiException::fromValidation
 * reads CODE) and counts toward the lock of SB-07; a locked user gets 429 account_locked (decision 54).
 */
final class CurrentPassword implements ValidationRule
{
    public const CODE = 'invalid_credentials';

    public function __construct(private readonly ?User $user) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $this->user === null || ! app(SignInService::class)->checkCurrentPassword($this->user, $value)) {
            $fail('errors.'.self::CODE)->translate();
        }
    }
}

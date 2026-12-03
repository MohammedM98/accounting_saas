<?php

namespace App\Modules\Core\Http\Requests;

use App\Modules\Core\Models\User;
use App\Support\Rules\CurrentPassword;
use App\Support\Rules\PasswordRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The password tab of S1-07: the current password (a wrong one counts toward the lock, decision 54)
 * and the new one under the shared rule of SB-07.
 */
final class ChangePasswordRequest extends FormRequest
{
    /** The user's own account: the session is the check. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $user = $this->user();

        return [
            'current_password' => ['required', 'string', new CurrentPassword($user instanceof User ? $user : null)],
            'password' => ['required', 'string', 'confirmed', new PasswordRule],
        ];
    }
}

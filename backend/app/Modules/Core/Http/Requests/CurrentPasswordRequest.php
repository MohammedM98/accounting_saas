<?php

namespace App\Modules\Core\Http\Requests;

use App\Modules\Core\Models\User;
use App\Support\Rules\CurrentPassword;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The current password, asked before turning two-factor on or off and before new recovery codes (S1-07, decision 55).
 * DisableTwoFactorRequest adds the company's requirement to the turn-off.
 */
class CurrentPasswordRequest extends FormRequest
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

        return ['current_password' => ['required', 'string', new CurrentPassword($user instanceof User ? $user : null)]];
    }
}

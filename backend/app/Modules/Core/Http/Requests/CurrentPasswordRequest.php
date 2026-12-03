<?php

namespace App\Modules\Core\Http\Requests;

use App\Modules\Core\Models\User;
use App\Support\Rules\CurrentPassword;
use Illuminate\Foundation\Http\FormRequest;

/** The current password, asked before new recovery codes or turning two-factor off (S1-07). */
final class CurrentPasswordRequest extends FormRequest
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

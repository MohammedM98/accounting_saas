<?php

namespace App\Modules\Core\Http\Requests;

use App\Support\Rules\PasswordRule;
use Illuminate\Foundation\Http\FormRequest;

/** The form of S1-04: the token and email of the link, and the new password. */
final class ResetPasswordRequest extends FormRequest
{
    /** A public route (SB-01). */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'ascii', 'email', 'max:191'],
            'password' => ['required', 'string', 'confirmed', new PasswordRule],
        ];
    }
}

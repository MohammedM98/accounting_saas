<?php

namespace App\Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The form of S1-01. Only the fields listed here reach the service (SB-04). */
final class LoginRequest extends FormRequest
{
    /** A public route (SB-01): anyone may try to sign in; the login limiter and the lockout hold them back. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'ascii', 'email', 'max:191'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ];
    }
}

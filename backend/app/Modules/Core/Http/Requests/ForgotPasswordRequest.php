<?php

namespace App\Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The form of S1-03. */
final class ForgotPasswordRequest extends FormRequest
{
    /** A public route (SB-01). */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['email' => ['required', 'string', 'ascii', 'email', 'max:191']];
    }
}

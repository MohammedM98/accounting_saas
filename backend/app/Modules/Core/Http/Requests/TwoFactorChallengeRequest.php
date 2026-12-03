<?php

namespace App\Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The sign-in challenge (S1-05): `code` or `recovery_code`. Only presence and type are checked here:
 * a code of the wrong shape is a wrong code (two_factor_invalid), counted as one.
 */
final class TwoFactorChallengeRequest extends FormRequest
{
    /** A public route (SB-01): the pending sign-in of the session is the check. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'code' => ['required_without:recovery_code', 'nullable', 'string', 'max:100'],
            'recovery_code' => ['nullable', 'string', 'max:100'],
        ];
    }
}

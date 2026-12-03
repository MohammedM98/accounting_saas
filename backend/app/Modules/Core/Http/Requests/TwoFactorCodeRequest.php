<?php

namespace App\Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A two-factor code: `code` to confirm the setup (S1-07), `code` or `recovery_code` at the sign-in
 * challenge (S1-05). Only presence and type are checked here: a code of the wrong shape is a wrong
 * code (two_factor_invalid), counted as one.
 */
final class TwoFactorCodeRequest extends FormRequest
{
    /** The challenge is public (SB-01) and confirm is the user's own: the pending sign-in or the session is the check. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        if (! $this->is('api/v1/two-factor-challenge')) {
            return ['code' => ['required', 'string', 'max:100']];
        }

        return [
            'code' => ['required_without:recovery_code', 'nullable', 'string', 'max:100'],
            'recovery_code' => ['nullable', 'string', 'max:100'],
        ];
    }
}

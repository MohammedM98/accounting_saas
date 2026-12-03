<?php

namespace App\Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The code that confirms the two-factor setup (S1-07). Only presence and type are checked here: a
 * code of the wrong shape is a wrong code (two_factor_invalid).
 */
final class TwoFactorCodeRequest extends FormRequest
{
    /** The user's own account: the session is the check. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['code' => ['required', 'string', 'max:100']];
    }
}

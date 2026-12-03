<?php

namespace App\Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The profile tab of S1-07: the name and the phone only; the email and the branch are not the user's to change (screens S1, point 8). */
final class UpdateProfileRequest extends FormRequest
{
    /** The user's own account: the session is the check. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
        ];
    }
}

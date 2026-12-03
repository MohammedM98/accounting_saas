<?php

namespace App\Modules\Core\Http\Requests;

use App\Modules\Core\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/** The form of S1-09 for an existing user: the fields of a new one, the password only when it is to change. */
final class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', User::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $user = $this->route('user');

        return StoreUserRequest::fields(['nullable'], $user instanceof User ? $user->id : null);
    }
}

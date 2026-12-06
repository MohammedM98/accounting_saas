<?php

namespace App\Modules\Core\Http\Requests;

use App\Modules\Core\Models\User;
use Closure;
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
        $fields = StoreUserRequest::fields(['nullable'], $user instanceof User ? $user : null);
        if ($user instanceof User && $user->id === $this->user()?->id) {
            // Decision 62: the caller's own password and email change in «حسابي», which asks for the current
            // password (decisions 54 and 55); here a stolen session would skip it.
            $fields['password'][] = fn (string $attribute, mixed $value, Closure $fail) => $fail(__('errors.own_password', [], 'ar'));
            $fields['email'][] = fn (string $attribute, mixed $value, Closure $fail) => mb_strtolower((string) $value) === mb_strtolower((string) $user->email)
                ?: $fail(__('errors.own_email', [], 'ar'));
        }

        return $fields;
    }
}

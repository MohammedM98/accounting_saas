<?php

namespace App\Modules\Core\Http\Requests;

use App\Modules\Core\Models\User;
use App\Support\Rules\PasswordRule;
use App\Support\Rules\TenantRules;
use App\Support\Rules\UniqueEmail;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The form of S1-09 for a new user. Only the fields listed here reach UserService (SB-04): the role
 * and the active branch are rows of this company (SB-03), the email is free on the whole platform
 * (V-32), and the owner gives the first password (screens S1, point 9).
 */
final class StoreUserRequest extends FormRequest
{
    /** Before the rules, which need the company: the platform owner gets 403, not the 500 of MissingTenant. */
    public function authorize(): bool
    {
        return $this->user()?->can('manage', User::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::fields(['required']);
    }

    /**
     * The fields of S1-09; $password says whether the password is required (new) or optional (edit).
     * On edit, $user keeps their own email and their branch, even one switched off since.
     *
     * @param  list<string>  $password
     * @return array<string, mixed>
     */
    public static function fields(array $password, ?User $user = null): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'string', 'ascii', 'email', 'max:191', new UniqueEmail($user?->id)],
            'phone' => ['nullable', 'string', 'max:30'],
            'role_id' => ['required', 'integer', TenantRules::exists('roles')],
            'branch_id' => ['nullable', 'integer', TenantRules::exists('branches')
                ->where(fn ($branches) => $branches->where('is_active', true)->orWhere('id', $user?->branch_id))],
            'password' => [...$password, 'string', 'confirmed', new PasswordRule],
        ];
    }
}

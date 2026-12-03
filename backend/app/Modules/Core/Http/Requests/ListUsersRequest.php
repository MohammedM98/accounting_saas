<?php

namespace App\Modules\Core\Http\Requests;

use App\Modules\Core\Models\User;
use App\Support\Rules\TenantRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The list parameters of S1-08 (conventions C4). A reader with audit.view but not users.manage (the
 * accountant, for the user filter of S1-13) gets names only, so may send only page, per_page, sort by
 * name and a search on the name: any other option is refused, so no hidden field is read back
 * through a filter, a sort or a search.
 */
final class ListUsersRequest extends FormRequest
{
    private const NAMES_ONLY = ['page', 'per_page', 'sort', 'search'];

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', User::class) ?? false;
    }

    /** Whether the reader gets id and name only. */
    public function namesOnly(): bool
    {
        return ! (bool) $this->user()?->can('manage', User::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $names = $this->namesOnly();

        return [
            'page' => ['integer', 'min:1'],
            'per_page' => ['integer', 'min:1', 'max:100'],
            'sort' => [Rule::in($names ? ['name', '-name'] : ['name', '-name', 'email', '-email', 'last_login_at', '-last_login_at'])],
            'search' => ['string', 'max:191', ...($names ? ['not_regex:/@/'] : [])],
            'filter' => ['array:role_id,is_active'],
            'filter.role_id' => ['integer', TenantRules::exists('roles')],
            'filter.is_active' => [Rule::in(['0', '1'])],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $this->namesOnly()) {
                return;
            }
            foreach (array_diff(array_keys($this->query()), self::NAMES_ONLY) as $option) {
                $validator->errors()->add((string) $option, __('errors.validation_failed', [], 'ar'));
            }
        }];
    }
}

<?php

namespace App\Modules\Core\Http\Requests;

use App\Modules\Core\Models\Branch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The list parameters of S1-11 (conventions C4). A reader without branches.manage gets the active branches only (decision 72). */
final class ListBranchesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Branch::class) ?? false;
    }

    public function activeOnly(): bool
    {
        return ! (bool) $this->user()?->can('manage', Branch::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'page' => ['integer', 'min:1'],
            'per_page' => ['integer', 'min:1', 'max:100'],
            'sort' => [Rule::in(['code', '-code', 'name', '-name'])],
            'search' => ['nullable', 'string', 'max:150'],
            'filter' => ['array:is_active'],
            'filter.is_active' => [Rule::in(['0', '1'])],
        ];
    }
}

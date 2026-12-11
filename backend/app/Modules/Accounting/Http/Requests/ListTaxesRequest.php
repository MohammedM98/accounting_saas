<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Models\Tax;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The list parameters of S3-03 and the tax pickers (docs/packages/PK-06.md section 1): 100 a page by default. */
final class ListTaxesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Tax::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'page' => ['integer', 'min:1'],
            'per_page' => ['integer', 'min:1', 'max:100'],
            'sort' => [Rule::in(['code', '-code', 'name', '-name', 'rate', '-rate'])],
            'search' => ['nullable', 'string', 'max:100'],
            'filter' => ['array:is_active'],
            'filter.is_active' => [Rule::in(['0', '1'])],
        ];
    }
}

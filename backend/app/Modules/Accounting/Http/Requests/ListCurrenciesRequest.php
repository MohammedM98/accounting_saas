<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Models\Currency;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The list parameters of S2-03 (conventions C4): sorted by code, filtered by status; no search (screens S2, S2-03). */
final class ListCurrenciesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Currency::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'page' => ['integer', 'min:1'],
            'per_page' => ['integer', 'min:1', 'max:100'],
            'sort' => [Rule::in(['code', '-code'])],
            'filter' => ['array:is_active'],
            'filter.is_active' => [Rule::in(['0', '1'])],
        ];
    }
}

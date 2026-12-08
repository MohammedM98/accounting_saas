<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Models\Account;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/**
 * The export of S2-01 (screens S1, point 2; screens S2, point 2): format xlsx or pdf, and the list's
 * sort, search and filters, which the file follows; no page, because the file holds the whole chart.
 */
final class ExportAccountsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('export', Account::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['format' => ['required', Rule::in(['xlsx', 'pdf'])]] + Arr::except((new ListAccountsRequest)->rules(), ['page', 'per_page']);
    }
}

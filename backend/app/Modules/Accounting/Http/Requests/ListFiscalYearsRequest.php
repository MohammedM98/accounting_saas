<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Models\FiscalYear;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The list parameters of S2-04 (conventions C4): newest first by default, filtered by status; no search. */
final class ListFiscalYearsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', FiscalYear::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'page' => ['integer', 'min:1'],
            'per_page' => ['integer', 'min:1', 'max:100'],
            'sort' => [Rule::in(['start_date', '-start_date'])],
            'filter' => ['array:status'],
            'filter.status' => [Rule::enum(FiscalYearStatus::class)],
        ];
    }
}

<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Rules\FiscalYearRange;
use App\Support\Rules\TenantRules;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The new-year dialog of S2-04. Only these fields reach FiscalYearService (SB-04): the status, the
 * periods and the sequences are the server's. The name is up to 20 characters, the series of the
 * year's numbers (decision 68), and free in the company (validation_failed); the dates follow V-05
 * (fiscal_year_invalid_range on end_date); the overlap is checked under the company's lock.
 */
final class StoreFiscalYearRequest extends FormRequest
{
    /** Before the rules, which need the company: the platform owner gets 403, not the 500 of MissingTenant. */
    public function authorize(): bool
    {
        return $this->user()?->can('manage', FiscalYear::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:20', 'bail', TenantRules::unique('fiscal_years')],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'bail', new FiscalYearRange($this->input('start_date'))],
        ];
    }
}

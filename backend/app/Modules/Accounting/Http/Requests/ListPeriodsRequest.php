<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Models\Period;
use Illuminate\Foundation\Http\FormRequest;

/** The periods of one year of S2-04, required; not paged (at most 12 rows), no other filter. A year of another company lists nothing (R-08). */
final class ListPeriodsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Period::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'filter' => ['required', 'array:fiscal_year_id'],
            'filter.fiscal_year_id' => ['required', 'integer', 'min:1'],
        ];
    }
}

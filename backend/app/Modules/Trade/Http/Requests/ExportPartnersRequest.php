<?php

namespace App\Modules\Trade\Http\Requests;

use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/**
 * The export of S3-01 (GET /api/v1/partners/export): format xlsx and the list's sort, search and
 * filters, which the file follows; a page is refused, because the file holds every row of the filters, always
 * with the balances.
 */
final class ExportPartnersRequest extends ListPartnersRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['format' => ['required', Rule::in(['xlsx'])], 'page' => ['prohibited'], 'per_page' => ['prohibited']]
            + Arr::except(parent::rules(), ['page', 'per_page', 'include']);
    }
}

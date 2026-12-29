<?php

namespace App\Modules\Trade\Http\Requests;

use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/**
 * The export of S3-05, S3-07 and S3-10 (GET /api/v1/invoices/export): format xlsx and the list's sort, search and filters,
 * the type required too, which gives the file its columns; a page is refused, because the file holds every row of the filters.
 */
final class ExportInvoicesRequest extends ListInvoicesRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['format' => ['required', Rule::in(['xlsx'])], 'page' => ['prohibited'], 'per_page' => ['prohibited']]
            + Arr::except(parent::rules(), ['page', 'per_page']);
    }
}

<?php

namespace App\Modules\Accounting\Http\Requests;

use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/**
 * The export of S2-05 (GET /api/v1/journal-entries/export): format xlsx and the list's sort, search
 * and filters, which the file follows; no page, because the file holds every row of the filters.
 */
final class ExportJournalEntriesRequest extends ListJournalEntriesRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['format' => ['required', Rule::in(['xlsx'])]] + Arr::except(parent::rules(), ['page', 'per_page']);
    }
}

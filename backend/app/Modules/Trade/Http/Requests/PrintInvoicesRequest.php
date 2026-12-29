<?php

namespace App\Modules\Trade\Http\Requests;

use App\Modules\Trade\Models\Invoice;
use Illuminate\Foundation\Http\FormRequest;

/** The bulk print of S3-05, S3-07 and S3-10 (GET /api/v1/invoices/print): the ticked ids; InvoicePrint refuses too many and another company's. */
final class PrintInvoicesRequest extends FormRequest
{
    /** Before the rules: the platform owner gets 403, not the 500 of MissingTenant. */
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Invoice::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['filter' => ['array:ids'], 'filter.ids' => ['required', 'array'], 'filter.ids.*' => ['integer', 'min:1']];
    }

    /** @return list<int> */
    public function ids(): array
    {
        return array_values(array_map(intval(...), (array) $this->validated('filter.ids')));
    }
}

<?php

namespace App\Modules\Trade\Http\Requests;

use App\Modules\Trade\Models\Invoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The PDF of S3-09 (GET /api/v1/invoices/{id}/export): format pdf only. */
final class ExportInvoiceRequest extends FormRequest
{
    /** Before the rules: the platform owner gets 403, not the 500 of MissingTenant. */
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Invoice::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['format' => ['required', Rule::in(['pdf'])]];
    }
}

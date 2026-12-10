<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Models\JournalEntry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The PDF of S2-07 (GET /api/v1/journal-entries/{id}/export): format pdf only. */
final class ExportJournalEntryRequest extends FormRequest
{
    /** Before the rules: the platform owner gets 403, not the 500 of MissingTenant. */
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', JournalEntry::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['format' => ['required', Rule::in(['pdf'])]];
    }
}

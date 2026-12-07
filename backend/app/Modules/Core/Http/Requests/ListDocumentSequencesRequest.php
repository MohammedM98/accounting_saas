<?php

namespace App\Modules\Core\Http\Requests;

use App\Modules\Core\Models\TenantSetting;
use Illuminate\Foundation\Http\FormRequest;

/** GET /api/v1/document-sequences (S1-12): `filter[series]`, a fiscal year's name, up to 20 characters (decision 68). */
final class ListDocumentSequencesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', TenantSetting::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'filter' => ['sometimes', 'array:series'],
            'filter.series' => ['sometimes', 'nullable', 'string', 'max:20'], // empty: the year that contains today
        ];
    }

    /** The series asked for, or null for the year that contains today. */
    public function series(): ?string
    {
        $series = $this->validated('filter.series');

        return is_string($series) ? $series : null;
    }
}

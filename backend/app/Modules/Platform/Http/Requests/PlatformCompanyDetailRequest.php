<?php

namespace App\Modules\Platform\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The page of the platform events in S5-06 (25 a page, the latest first). */
final class PlatformCompanyDetailRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('platform') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['events_page' => ['integer', 'min:1']];
    }

    public function eventsPage(): int
    {
        return (int) $this->validated('events_page', 1);
    }
}

<?php

namespace App\Modules\Platform\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The suspension dialog of S5-06: an optional note, kept in the platform's audit row only (S5 SB-08). */
final class SuspendRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('platform') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['notes' => ['nullable', 'string', 'max:500']];
    }
}

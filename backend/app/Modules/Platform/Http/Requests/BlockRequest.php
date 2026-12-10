<?php

namespace App\Modules\Platform\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The block and unblock confirmation of S5-06: the company's name typed again, compared by CompanyBlockService. */
final class BlockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('platform') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['confirm_name' => ['required', 'string', 'max:255']];
    }
}

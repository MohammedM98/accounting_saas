<?php

namespace App\Modules\Core\Http\Requests;

use App\Modules\Core\Models\Branch;
use Illuminate\Foundation\Http\FormRequest;

/** The form of S1-11 for an existing branch: the fields of a new one, its own code kept. */
final class UpdateBranchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', Branch::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $branch = $this->route('branch');

        return StoreBranchRequest::fields($branch instanceof Branch ? $branch : null);
    }
}

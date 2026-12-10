<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Models\CostCenter;
use Illuminate\Foundation\Http\FormRequest;

/** The dialog of S2-08 for an existing center: the fields of a new one, its own code kept. */
final class UpdateCostCenterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', CostCenter::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $center = $this->route('costCenter');

        return StoreCostCenterRequest::fields($center instanceof CostCenter ? $center : null);
    }
}

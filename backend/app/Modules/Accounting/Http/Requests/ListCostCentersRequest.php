<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Models\CostCenter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The list parameters of S2-08 and the cost-center pickers (docs/packages/PK-05.md section 1,
 * conventions C4): 100 a page by default; filter[parent_id] an id or null (the top level); is_group
 * and is_active 0 or 1; postable 1 only (final and active).
 */
final class ListCostCentersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', CostCenter::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $flag = [Rule::in(['0', '1'])];

        return [
            'page' => ['integer', 'min:1'],
            'per_page' => ['integer', 'min:1', 'max:100'],
            'sort' => [Rule::in(['code', '-code', 'name', '-name'])],
            'search' => ['nullable', 'string', 'max:150'],
            'filter' => ['array:parent_id,is_group,is_active,postable'],
            'filter.parent_id' => ['string', 'regex:/^(null|[1-9][0-9]{0,17})\z/'],
            'filter.is_group' => $flag,
            'filter.is_active' => $flag,
            'filter.postable' => [Rule::in(['1'])], // a narrowing filter: 1 or absent, so 0 never reads as its opposite
        ];
    }
}

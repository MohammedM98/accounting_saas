<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Models\CostCenter;
use App\Support\Rules\TenantRules;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The dialog of S2-08 for a new center. Only these fields reach CostCenterService (SB-04): is_active
 * has its own routes. The code once in the company and the parent a group of the company answer
 * validation_failed on their field (screens S2, point 4); an id of another company does not exist
 * here (R-08). The loop check (the center itself or one of its children) is the service's.
 */
final class StoreCostCenterRequest extends FormRequest
{
    /** Before the rules, which need the company: the platform owner gets 403, not the 500 of MissingTenant. */
    public function authorize(): bool
    {
        return $this->user()?->can('manage', CostCenter::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::fields(null);
    }

    /**
     * The fields of S2-08; $center is the center being edited, whose own code is no clash.
     *
     * @return array<string, mixed>
     */
    public static function fields(?CostCenter $center): array
    {
        return [
            'parent_id' => ['nullable', 'integer', 'bail', TenantRules::exists('cost_centers'), function (string $attribute, mixed $value, Closure $fail): void {
                if (CostCenter::query()->whereKey($value)->value('is_group') !== true) {
                    $fail(__('errors.cost_center_parent', [], 'ar'));
                }
            }],
            'code' => ['required', 'string', 'max:20', TenantRules::unique('cost_centers', $center?->id)],
            'name' => ['required', 'string', 'max:150'],
            'is_group' => ['sometimes', 'boolean'],
        ];
    }
}

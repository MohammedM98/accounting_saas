<?php

namespace App\Modules\Core\Http\Requests;

use App\Modules\Core\Models\Branch;
use App\Support\Rules\TenantRules;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The form of S1-11 for a new branch. Only these fields reach BranchService (SB-04): is_default and
 * is_active have their own routes. The code is unique in the company (SB-03); the limits are the
 * columns', the address as the company's (decision 72).
 */
final class StoreBranchRequest extends FormRequest
{
    /** Before the rules, which need the company: the platform owner gets 403, not the 500 of MissingTenant. */
    public function authorize(): bool
    {
        return $this->user()?->can('manage', Branch::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::fields(null);
    }

    /**
     * The fields of S1-11; $branch is the branch being edited, whose own code is no clash.
     *
     * @return array<string, mixed>
     */
    public static function fields(?Branch $branch): array
    {
        return [
            'code' => ['required', 'string', 'max:20', TenantRules::unique('branches', $branch?->id)],
            'name' => ['required', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:500'],
            'phone' => ['nullable', 'string', 'max:30'],
        ];
    }
}

<?php

namespace App\Modules\Platform\Http\Requests;

use App\Modules\Platform\Enums\BillingCycle;
use App\Modules\Platform\Models\Subscription;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The renewal dialog of S5-01: an active plan, a cycle and an optional message, sent in the email and never stored. */
final class RenewalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', Subscription::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'plan_id' => ['required', 'integer', Rule::exists('plans', 'id')->where('is_active', true)],
            'billing_cycle' => ['required', Rule::enum(BillingCycle::class)],
            'message' => ['nullable', 'string', 'max:1000'],
        ];
    }
}

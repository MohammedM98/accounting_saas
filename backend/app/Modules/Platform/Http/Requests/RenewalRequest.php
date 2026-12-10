<?php

namespace App\Modules\Platform\Http\Requests;

use App\Modules\Platform\Enums\BillingCycle;
use App\Modules\Platform\Models\Subscription;
use App\Modules\Platform\Services\CurrentSubscription;
use App\Support\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The renewal dialog of S5-01: an active plan, or the company's current plan even when switched off (the
 * dialog's default, decision 105), a cycle and an optional message, sent in the email and never stored.
 */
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
            'plan_id' => ['required', 'integer', Rule::exists('plans', 'id')->where(fn (Builder $q) => $q->where('is_active', true)
                ->orWhere('id', app(CurrentSubscription::class)->for(app(TenantContext::class)->id())?->plan_id))],
            'billing_cycle' => ['required', Rule::enum(BillingCycle::class)],
            'message' => ['nullable', 'string', 'max:1000'],
        ];
    }
}

<?php

namespace App\Modules\Platform\Http\Requests;

use App\Modules\Platform\Enums\BillingCycle;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The paid-period dialog of S5-06. The shape only: an active plan, the company's limits (V-32), and the
 * start and end against today and the running period are SubscriptionService::recordPaidPeriod's.
 */
final class RecordPeriodRequest extends FormRequest
{
    /** A day the subscriptions' timestamp columns hold (1970 to January 2038): beyond them, 422, not a 500 from MySQL. */
    public const STORABLE = ['date_format:Y-m-d', 'after:1970-01-01', 'before:2038-01-01'];

    public function authorize(): bool
    {
        return $this->user()?->can('platform') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'plan_id' => ['required', 'integer'],
            'billing_cycle' => ['required', Rule::enum(BillingCycle::class)],
            'starts_at' => ['nullable', ...self::STORABLE],
            'current_period_ends_at' => ['required', ...self::STORABLE],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}

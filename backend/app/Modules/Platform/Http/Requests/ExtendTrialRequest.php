<?php

namespace App\Modules\Platform\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The trial-extension dialog of S5-06: the new last day; the rest is SubscriptionService::extendTrial's. */
final class ExtendTrialRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('platform') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['trial_ends_at' => ['required', ...RecordPeriodRequest::STORABLE]];
    }
}

<?php

namespace App\Modules\Platform\Http\Resources;

use App\Modules\Platform\Models\Subscription;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The answer of GET /api/v1/platform/dashboard (S5-04 part 5). Moments are UTC, ISO 8601; amounts
 * are four-decimal strings in the plan's currency. Nothing of a company's books (S5 section 1.2).
 *
 * @property array<string, mixed> $resource
 */
final class PlatformDashboardResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $due = fn (Subscription $s) => [
            'tenant' => ['id' => $s->tenant->id, 'name' => $s->tenant->name],
            'plan' => ['id' => $s->plan->id, 'name_ar' => $s->plan->name_ar],
            'trial_ends_at' => $s->trial_ends_at?->toIso8601ZuluString(),
            'current_period_ends_at' => $s->current_period_ends_at?->toIso8601ZuluString(),
        ];

        return [
            'figures' => $this->resource['figures'],
            'mrr' => $this->resource['mrr'],
            'new_by_month' => $this->resource['new_by_month'],
            'by_status' => $this->resource['by_status'],
            'trials_ending' => $this->resource['trials_ending']->map($due)->all(),
            'renewals_due' => $this->resource['renewals_due']->map($due)->all(),
        ];
    }
}

<?php

namespace App\Modules\Platform\Http\Resources;

use App\Modules\Platform\Models\Plan;
use App\Modules\Platform\Services\PlanService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A plan as S5-07 shows it (part 5): prices as decimal strings, subscriptions_count (PlanList), is_default
 * from the configuration; over_limit_count only in the answer of a change (PUT).
 *
 * @property Plan $resource
 */
final class PlanResource extends JsonResource
{
    private ?int $overLimitCount = null;

    public function withOverLimitCount(int $count): self
    {
        $this->overLimitCount = $count;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $plan = $this->resource;

        return [
            'id' => $plan->id,
            'code' => $plan->code,
            'name_ar' => $plan->name_ar,
            'price_monthly' => $plan->price_monthly,
            'price_yearly' => $plan->price_yearly,
            'currency_code' => $plan->currency_code,
            'max_users' => $plan->max_users,
            'max_branches' => $plan->max_branches,
            'trial_days' => $plan->trial_days,
            'is_active' => $plan->is_active,
            'subscriptions_count' => (int) $plan->getAttribute('subscriptions_count'),
            'is_default' => PlanService::isDefault($plan),
            'over_limit_count' => $this->when($this->overLimitCount !== null, $this->overLimitCount),
        ];
    }
}

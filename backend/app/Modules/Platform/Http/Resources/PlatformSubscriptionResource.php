<?php

namespace App\Modules\Platform\Http\Resources;

use App\Modules\Platform\Models\Subscription;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The answer of the platform owner's subscription actions (S5-06): the row as S5-06's history shows it,
 * 201 when it was just added (a paid period, a longer trial), 200 when changed (a suspension).
 *
 * @property Subscription $resource
 */
final class PlatformSubscriptionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return PlatformCompanyDetailResource::subscription($this->resource);
    }
}

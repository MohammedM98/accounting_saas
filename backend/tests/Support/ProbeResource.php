<?php

namespace Tests\Support;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The Resource of TestRoutes: lists its fields, money as MoneyCast gives it (R-09).
 *
 * @mixin ProbeAmount
 */
final class ProbeResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray($request): array
    {
        return ['id' => $this->id, 'amount' => $this->amount];
    }
}

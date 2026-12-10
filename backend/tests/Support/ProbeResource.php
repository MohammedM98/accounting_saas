<?php

namespace Tests\Support;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The Resource of TestRoutes: lists its fields, money as MoneyCast gives it (R-09).
 *
 * @mixin ProbeAmount
 */
final class ProbeResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'amount' => $this->amount];
    }
}

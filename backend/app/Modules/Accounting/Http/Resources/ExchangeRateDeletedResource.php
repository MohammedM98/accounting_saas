<?php

namespace App\Modules\Accounting\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** The answer of a rate deleted (DELETE /api/v1/exchange-rates/{id}). */
final class ExchangeRateDeletedResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return ['deleted' => true];
    }
}

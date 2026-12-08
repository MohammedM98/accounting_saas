<?php

namespace App\Modules\Accounting\Http\Resources;

use App\Modules\Accounting\Models\ExchangeRate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The answer of GET /api/v1/exchange-rates/latest: currency_id, rate and rate_date (null for the base
 * currency's rate 1), or data null when the currency has no rate on or before the date, so the
 * document form asks the user to type it (S2-03 API part).
 */
final class LatestRateResource extends JsonResource
{
    public function __construct(?ExchangeRate $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $rate = $this->resource;
        if (! $rate instanceof ExchangeRate) {
            return ['data' => null]; // already wrapped: the answer is {"data": null}, not {"data": []}
        }

        // An unsaved rate is the base currency's rate 1, which has no date.
        return ['currency_id' => $rate->currency_id, 'rate' => $rate->rate, 'rate_date' => $rate->exists ? $rate->rate_date->toDateString() : null];
    }
}

<?php

namespace App\Modules\Accounting\Http\Resources;

use App\Modules\Accounting\Models\ExchangeRate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A rate of S2-03 (docs/packages/PK-04.md section 1): the rate as a string of eight decimals, its
 * date as Y-m-d, and the user who entered it.
 *
 * @mixin ExchangeRate
 */
final class ExchangeRateResource extends JsonResource
{
    public function __construct(ExchangeRate $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'currency_id' => $this->currency_id,
            'rate_date' => $this->rate_date->toDateString(),
            'rate' => $this->rate,
            'created_by' => ['id' => $this->created_by, 'name' => $this->creator?->name],
            'updated_at' => $this->updated_at?->toJSON(),
        ];
    }
}

<?php

namespace App\Modules\Accounting\Http\Resources;

use App\Modules\Accounting\Models\Currency;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;

/**
 * A currency of S2-03 (docs/packages/PK-04.md section 1), with the rate of its latest stored
 * rate_date as CurrencyService reads it; the base currency counts at rate 1 with no date
 * (conventions C2, decision 85), as GET /api/v1/exchange-rates/latest answers it.
 *
 * @mixin Currency
 */
final class CurrencyResource extends JsonResource
{
    public const BASE_RATE = '1.00000000';

    public function __construct(Currency $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        if (! array_key_exists('latest_rate', $this->resource->getAttributes())) {
            throw new LogicException('A currency is answered as CurrencyService reads it, with its latest rate.');
        }

        return [
            'id' => $this->id,
            'code' => $this->code,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'symbol' => $this->symbol,
            'decimal_places' => $this->decimal_places,
            'is_base' => $this->is_base,
            'is_active' => $this->is_active,
            'latest_rate' => $this->is_base ? self::BASE_RATE : $this->getAttribute('latest_rate'),
            'latest_rate_date' => $this->is_base ? null : $this->getAttribute('latest_rate_date'),
        ];
    }
}

<?php

namespace App\Support\Casts;

use App\Support\Money;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * A decimal(18,4) column as a four-decimal string, both ways; a float is refused (R-09).
 * Only for decimal(18,4) amount columns: a rate column or an aggregate with more decimals is refused.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
final class MoneyCast implements CastsAttributes
{
    /** @param  array<string, mixed>  $attributes */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : Money::format($value);
    }

    /** @param  array<string, mixed>  $attributes */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : Money::format($value);
    }
}

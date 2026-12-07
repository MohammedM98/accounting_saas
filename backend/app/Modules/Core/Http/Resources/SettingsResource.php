<?php

namespace App\Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The answer of GET and PUT /api/v1/settings (S1-12 part 5), as SettingsService::read() lists it: the
 * company's fields, every setting key of the screen (logo_url the path of the logo's route, never the
 * stored file's path) and whether the base currency is locked (V-09).
 */
final class SettingsResource extends JsonResource
{
    /** @param  array{company: array<string, mixed>, settings: array<string, mixed>, base_currency_locked: bool}  $resource */
    public function __construct(array $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> the shape SettingsService::read() builds, field by field */
    public function toArray(Request $request): array
    {
        /** @var array<string, mixed> */
        return $this->resource;
    }
}

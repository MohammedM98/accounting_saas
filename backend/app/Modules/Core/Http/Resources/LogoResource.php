<?php

namespace App\Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** The answer of POST and DELETE /api/v1/settings/logo: the logo's URL, the path of its own route, or null (S1-12). */
final class LogoResource extends JsonResource
{
    public function __construct(?string $url)
    {
        parent::__construct($url);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return ['logo_url' => $this->resource];
    }
}

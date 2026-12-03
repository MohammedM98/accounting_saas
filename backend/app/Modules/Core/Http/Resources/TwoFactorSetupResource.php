<?php

namespace App\Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** The answer of POST /api/v1/me/two-factor: the QR code and the setup key, shown once (screens S1, point 5). */
final class TwoFactorSetupResource extends JsonResource
{
    /** @param  array{qr_svg: string, setup_key: string}  $resource */
    public function __construct(array $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return ['qr_svg' => $this->resource['qr_svg'], 'setup_key' => $this->resource['setup_key']];
    }
}

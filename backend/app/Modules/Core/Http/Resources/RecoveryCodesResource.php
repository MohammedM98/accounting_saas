<?php

namespace App\Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** The answer of confirming two-factor and of new recovery codes: the eight codes, shown once (screens S1, point 5). */
final class RecoveryCodesResource extends JsonResource
{
    /** @param  list<string>  $resource */
    public function __construct(array $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return ['recovery_codes' => $this->resource];
    }
}

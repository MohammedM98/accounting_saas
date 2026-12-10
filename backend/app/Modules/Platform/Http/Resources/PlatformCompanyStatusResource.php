<?php

namespace App\Modules\Platform\Http\Resources;

use App\Modules\Core\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The answer of a block or unblock (S5-06): the company's id and its status after it.
 *
 * @property Tenant $resource
 */
final class PlatformCompanyStatusResource extends JsonResource
{
    /** @return array{id: int, status: string} */
    public function toArray(Request $request): array
    {
        return ['id' => $this->resource->id, 'status' => $this->resource->status->value];
    }
}

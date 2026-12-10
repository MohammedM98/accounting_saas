<?php

namespace App\Modules\Accounting\Http\Resources;

use App\Modules\Accounting\Models\CostCenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A cost center of S2-08 (docs/packages/PK-05.md section 1): the list fields, and parent when it was
 * read (GET /api/v1/cost-centers/{id}). path is set on search hits only; children_count is left out
 * when it was not counted, never answered as 0.
 *
 * @mixin CostCenter
 */
final class CostCenterResource extends JsonResource
{
    public function __construct(CostCenter $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'parent_id' => $this->parent_id,
            'code' => $this->code,
            'name' => $this->name,
            'is_group' => $this->is_group,
            'is_active' => $this->is_active,
            'children_count' => $this->whenCounted('children'),
            'path' => $this->getAttribute('path'),
            'parent' => $this->whenLoaded('parent', fn () => $this->parent
                ? ['id' => $this->parent->id, 'code' => $this->parent->code, 'name' => $this->parent->name] : null),
        ];
    }
}

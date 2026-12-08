<?php

namespace App\Modules\Accounting\Http\Resources;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Queries\AccountTree;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An account of S2-01 and S2-02 (docs/packages/PK-04.md section 1): the list fields, and parent when
 * it was read (GET /api/v1/accounts/{id}). path is set on search hits only; children_count is left out
 * when it was not counted, never answered as 0. No balance before PK-05.
 *
 * @mixin Account
 */
final class AccountResource extends JsonResource
{
    public function __construct(Account $resource)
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
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'type' => $this->type->value,
            'normal_balance' => $this->normal_balance->value,
            'is_group' => $this->is_group,
            'level' => $this->level,
            'currency' => $this->currency ? ['id' => $this->currency->id, 'code' => $this->currency->code] : null,
            'system_key' => $this->system_key,
            'is_active' => $this->is_active,
            'is_control' => in_array($this->system_key, AccountTree::CONTROL, true),
            'children_count' => $this->whenCounted('children'),
            'path' => $this->getAttribute('path'),
            'parent' => $this->whenLoaded('parent', fn () => $this->parent
                ? ['id' => $this->parent->id, 'code' => $this->parent->code, 'name_ar' => $this->parent->name_ar] : null),
        ];
    }
}

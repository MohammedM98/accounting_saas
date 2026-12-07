<?php

namespace App\Modules\Core\Http\Resources;

use App\Modules\Core\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A row of S1-13 part 5, as AuditLogQuery reads it (with `user_name` and `label`). The values are
 * answered as stored: AuditLogger never writes a secret into them (R-11).
 *
 * @mixin AuditLog
 */
final class AuditLogResource extends JsonResource
{
    public function __construct(AuditLog $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'created_at' => $this->created_at->toIso8601ZuluString(),
            'event' => $this->event,
            'auditable_type' => $this->auditable_type,
            'auditable_id' => $this->auditable_id,
            'label' => $this->resource->getAttribute('label'),
            'user' => $this->user_id === null ? null : ['id' => $this->user_id, 'name' => $this->resource->getAttribute('user_name')],
            'ip_address' => $this->ip_address,
            'user_agent' => $this->user_agent,
            'old_values' => $this->old_values,
            'new_values' => $this->new_values,
        ];
    }
}

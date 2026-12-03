<?php

namespace App\Modules\Core\Http\Resources;

use App\Modules\Core\Abilities;
use App\Modules\Core\Models\Permission;
use App\Modules\Core\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A row of GET /api/v1/roles (S1-10 part 5): the role, its abilities in the order of conventions C5,
 * and its active users. Needs the permissions loaded and users_count counted (CompanyRoles::list).
 *
 * @mixin Role
 */
final class RoleResource extends JsonResource
{
    public function __construct(Role $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'key' => $this->key,
            'name_ar' => $this->name_ar,
            'is_system' => $this->is_system,
            'abilities' => Abilities::inOrder($this->permissions->map(fn (Permission $permission) => $permission->ability)->all()),
            'users_count' => $this->users_count,
        ];
    }
}

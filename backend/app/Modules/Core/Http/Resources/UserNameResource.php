<?php

namespace App\Modules\Core\Http\Resources;

use App\Modules\Core\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A row of GET /api/v1/users for audit.view without users.manage: the id and the name, for the user
 * filter of S1-13, and nothing else.
 *
 * @mixin User
 */
final class UserNameResource extends JsonResource
{
    public function __construct(User $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'name' => $this->name];
    }
}

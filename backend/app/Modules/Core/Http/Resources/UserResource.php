<?php

namespace App\Modules\Core\Http\Resources;

use App\Modules\Core\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A user of S1-08 part 5 and S1-09 part 5, with its role and branch loaded. No secret: the password,
 * the remember token and the two-factor secret and codes never leave the server; two-factor is only
 * on or off. Moments are UTC, ISO 8601.
 *
 * @mixin User
 */
final class UserResource extends JsonResource
{
    public function __construct(User $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'is_active' => (bool) $this->is_active,
            'is_owner' => (bool) $this->is_owner,
            'two_factor_enabled' => $this->two_factor_confirmed_at !== null,
            'last_login_at' => $this->last_login_at?->toIso8601ZuluString(),
            'email_verified_at' => $this->email_verified_at?->toIso8601ZuluString(),
            'role' => $this->role === null ? null : ['id' => $this->role->id, 'key' => $this->role->key, 'name_ar' => $this->role->name_ar],
            'branch' => $this->branch === null ? null : ['id' => $this->branch->id, 'name' => $this->branch->name],
        ];
    }
}

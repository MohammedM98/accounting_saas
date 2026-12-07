<?php

namespace App\Modules\Core\Http\Resources;

use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The answer of GET /api/v1/me, the fields of S1-06 part 5: the role and its abilities (none for the
 * platform owner, who has no role), the company's two-factor requirement and the settings part of the header
 * (PK-03, decision 45), no subscription and never read-only until PK-10. The platform owner has no company, so company
 * and company_header are null. Moments are UTC, ISO 8601.
 *
 * @mixin User
 */
final class MeResource extends JsonResource
{
    public function __construct(User $resource)
    {
        parent::__construct($resource);
    }

    /**
     * The user object, also the answer of PUT /api/v1/me (S1-07).
     *
     * @return array<string, mixed>
     */
    public static function userOf(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'branch_id' => $user->branch_id,
            // The default branch by name for S1-07 (decision 57), also when it is switched off.
            'branch' => $user->branch === null ? null : ['id' => $user->branch->id, 'name' => $user->branch->name],
            // (bool): a model just saved has no value yet for a column left to its database default.
            'is_owner' => (bool) $user->is_owner,
            'is_platform_owner' => (bool) $user->is_platform_owner,
            'email_verified_at' => $user->email_verified_at?->toIso8601ZuluString(),
            'two_factor_enabled' => $user->two_factor_confirmed_at !== null,
            // The moment it was turned on, which S1-07 shows (decision 58); a date, not a secret, named apart from
            // the hidden column, which SB-08 keeps out of every answer.
            'two_factor_enabled_at' => $user->two_factor_confirmed_at?->toIso8601ZuluString(),
            'role' => $user->role === null ? null : ['key' => $user->role->key, 'name_ar' => $user->role->name_ar],
        ];
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $tenant = $this->tenant;
        $settings = $tenant === null ? [] : TenantSetting::values();

        return [
            'user' => self::userOf($this->resource),
            'abilities' => $this->resource->abilities(),
            'company' => $tenant === null ? null : [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'base_currency_code' => $tenant->base_currency_code,
                'timezone' => $tenant->timezone,
                'status' => $tenant->status->value,
            ],
            'subscription' => null, // PK-10
            'read_only' => false, // PK-10
            'require_two_factor' => ($settings['require_two_factor'] ?? false) === true,
            // Every signed-in user of the company reads it: every printed document carries it (decision 45).
            'company_header' => $tenant === null ? null : [
                'name' => $tenant->name,
                'legal_name' => $tenant->legal_name,
                'tax_number' => $tenant->tax_number,
                'address' => $settings['company_address'] ?? null,
                'phone' => $settings['company_phone'] ?? null,
                'email' => $settings['company_email'] ?? null,
                'has_logo' => isset($settings['logo_path']),
            ],
        ];
    }
}

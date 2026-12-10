<?php

namespace App\Modules\Platform\Http\Resources;

use App\Modules\Core\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * One row of GET /api/v1/platform/companies (S5-05 part 5), from CompanyList's columns. The
 * subscription's status is V-33's state, so it agrees with the filter and meta.stats; moments are
 * UTC, ISO 8601. Nothing of the company's books (S5 section 1.2).
 *
 * @property Tenant $resource
 */
final class PlatformCompanyResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $row = $this->resource;
        $value = fn (string $key) => $row->getAttribute($key);

        return [
            'id' => $row->id,
            'name' => $row->name,
            'legal_name' => $row->legal_name,
            'tax_number' => $row->tax_number,
            'status' => $row->status->value,
            'created_at' => $row->created_at?->toIso8601ZuluString(),
            'owner' => $value('owner_id') === null ? null
                : ['id' => (int) $value('owner_id'), 'name' => $value('owner_name'), 'email' => $value('owner_email')],
            'subscription' => $value('subscription_id') === null ? null : [
                'id' => (int) $value('subscription_id'),
                'status' => $value('subscription_state'),
                'billing_cycle' => $value('billing_cycle'),
                'trial_ends_at' => self::moment($value('trial_ends_at')),
                'current_period_ends_at' => self::moment($value('current_period_ends_at')),
                'plan' => ['id' => (int) $value('plan_id'), 'code' => $value('plan_code'), 'name_ar' => $value('plan_name_ar')],
            ],
            'ends_at' => self::moment($value('ends_at')),
            'users_count' => (int) $value('users_count'),
            'last_login_at' => self::moment($value('last_login_at')),
        ];
    }

    /** A joined column's moment as stored (UTC), ISO 8601; null stays null. */
    private static function moment(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse((string) $value, 'UTC')->toIso8601ZuluString();
    }
}

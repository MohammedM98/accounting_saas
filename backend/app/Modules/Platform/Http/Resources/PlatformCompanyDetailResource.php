<?php

namespace App\Modules\Platform\Http\Resources;

use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Platform\Models\Subscription;
use App\Modules\Platform\Services\CurrentSubscription;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * The answer of GET /api/v1/platform/companies/{id} (S5-06 part 5), from CompanyDetail, with the
 * events' pager in meta.events. The current row's status is V-33's state; the other rows are as stored. Moments are UTC, ISO 8601.
 * Nothing of the company's books, nor a count of them (S5 section 1.2).
 *
 * @property array{tenant: Tenant, owner: User|null, usage: array{users_count: int, branches_count: int},
 *     subscriptions: Collection<int, Subscription>, events: LengthAwarePaginator<int, AuditLog>, users: Collection<int, string>} $resource
 */
final class PlatformCompanyDetailResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $tenant = $this->resource['tenant'];
        $owner = $this->resource['owner'];
        $subscriptions = $this->resource['subscriptions'];
        $current = $subscriptions->firstWhere('is_current', true);
        $users = $this->resource['users'];

        return [
            'id' => $tenant->id,
            'name' => $tenant->name,
            'legal_name' => $tenant->legal_name,
            'tax_number' => $tenant->tax_number,
            'country_code' => $tenant->country_code,
            'base_currency_code' => $tenant->base_currency_code,
            'timezone' => $tenant->timezone,
            'status' => $tenant->status->value,
            'created_at' => $tenant->created_at?->toIso8601ZuluString(),
            'owner' => $owner === null ? null : [
                'id' => $owner->id,
                'name' => $owner->name,
                'email' => $owner->email,
                'phone' => $owner->phone,
                'email_verified_at' => $owner->email_verified_at?->toIso8601ZuluString(),
                'last_login_at' => $owner->last_login_at?->toIso8601ZuluString(),
            ],
            'usage' => $this->resource['usage'],
            // The current row's state is V-33's, as the list shows it; the history is as stored.
            'subscription' => $current === null ? null : array_replace(self::subscription($current), ['status' => CurrentSubscription::state($current)]),
            'subscriptions' => $subscriptions->map(self::subscription(...))->all(),
            'events' => collect($this->resource['events']->items())->map(fn (AuditLog $event) => [
                'id' => $event->id,
                'event' => $event->event,
                'created_at' => $event->created_at->toIso8601ZuluString(),
                'user' => $event->user_id === null ? null : ['id' => $event->user_id, 'name' => $users[$event->user_id] ?? null],
                'new_values' => $event->new_values,
            ])->all(),
        ];
    }

    /** @return array<string, array<string, array<string, int>>> */
    public function with(Request $request): array
    {
        $events = $this->resource['events'];

        return ['meta' => ['events' => ['page' => $events->currentPage(), 'per_page' => $events->perPage(), 'total' => $events->total()]]];
    }

    /** @return array<string, mixed> one subscription row as S5-06 shows it; also the answer of its actions (PK-10-P3-07) */
    public static function subscription(Subscription $s): array
    {
        return [
            'id' => $s->id,
            'status' => $s->status->value,
            'billing_cycle' => $s->billing_cycle?->value,
            'starts_at' => $s->starts_at->toIso8601ZuluString(),
            'trial_ends_at' => $s->trial_ends_at?->toIso8601ZuluString(),
            'current_period_ends_at' => $s->current_period_ends_at?->toIso8601ZuluString(),
            'suspended_at' => $s->suspended_at?->toIso8601ZuluString(),
            'notes' => $s->notes,
            'plan' => ['id' => $s->plan->id, 'code' => $s->plan->code, 'name_ar' => $s->plan->name_ar,
                'max_users' => $s->plan->max_users, 'max_branches' => $s->plan->max_branches],
        ];
    }
}

<?php

namespace App\Modules\Platform\Queries;

use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Platform\Models\Subscription;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * One company for S5-06 (GET /api/v1/platform/companies/{id}), read as no company: the tenants row,
 * its owner, its active users and branches counted, its subscription rows newest first, and the
 * platform events (audit_logs with tenant_id NULL) about the company or one of its subscriptions, 25
 * a page. Never its books, nor a count of them, nor its own audit rows (screens S5 section 1.2).
 */
final class CompanyDetail
{
    public const EVENTS_PER_PAGE = 25;

    /**
     * @return array{tenant: Tenant, owner: User|null, usage: array{users_count: int, branches_count: int},
     *     subscriptions: Collection<int, Subscription>, events: LengthAwarePaginator<int, AuditLog>, users: Collection<int, string>}
     */
    public function run(int $id, int $eventsPage): array
    {
        $tenant = Tenant::query()->findOrFail($id);
        $subscriptions = Subscription::forPlatform()->with('plan')->where('tenant_id', $id)
            ->orderByDesc('starts_at')->orderByDesc('id')->get();
        $events = AuditLog::forPlatform()
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('auditable_type', 'tenants')->where('auditable_id', $id))
                ->orWhere(fn ($q) => $q->where('auditable_type', 'subscriptions')->whereIn('auditable_id', $subscriptions->modelKeys())))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(self::EVENTS_PER_PAGE, ['*'], 'events_page', $eventsPage);

        return [
            'tenant' => $tenant,
            'owner' => User::forPlatform()->where('tenant_id', $id)->where('is_owner', true)->orderBy('id')->first(),
            'usage' => [
                'users_count' => User::forPlatform()->where('tenant_id', $id)->where('is_active', true)->count(),
                'branches_count' => Branch::forPlatform()->where('tenant_id', $id)->where('is_active', true)->count(),
            ],
            'subscriptions' => $subscriptions,
            'events' => $events,
            // A platform event's user is the platform owner or none (writeWithoutCompany): their names, by id.
            'users' => User::forPlatform()->whereNull('tenant_id')
                ->whereIn('id', collect($events->items())->pluck('user_id')->filter()->unique()->all())->pluck('name', 'id'),
        ];
    }
}

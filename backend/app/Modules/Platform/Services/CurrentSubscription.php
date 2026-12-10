<?php

namespace App\Modules\Platform\Services;

use App\Modules\Core\Models\Tenant;
use App\Modules\Platform\Enums\SubscriptionStatus;
use App\Modules\Platform\Models\Subscription;
use App\Support\TenantContext;
use Illuminate\Support\Carbon;

/**
 * A company's current subscription row and V-33's rule (PK-10 section 1). Read once per request or
 * job (a scoped instance); SubscriptionService forgets a company's row when it changes it. Read-only
 * when the row is expired or suspended, when a trial or a paid period is past its end before the
 * hourly job ran, and when the company has no current row (fails closed).
 */
class CurrentSubscription
{
    /** @var array<int, Subscription|null> */
    private array $rows = [];

    public function __construct(private readonly TenantContext $context) {}

    public function for(int $tenantId): ?Subscription
    {
        if (! array_key_exists($tenantId, $this->rows)) {
            $this->rows[$tenantId] = $this->context->run($tenantId,
                fn () => Subscription::with('plan')->where('is_current', true)->first());
        }

        return $this->rows[$tenantId];
    }

    public function forget(int $tenantId): void
    {
        unset($this->rows[$tenantId]);
    }

    public function isReadOnly(int $tenantId): bool
    {
        return self::readOnly($this->for($tenantId));
    }

    /** V-33's rule on one row, as read (SubscriptionService reads it under the company's lock). */
    public static function readOnly(?Subscription $row): bool
    {
        if ($row === null || in_array($row->status, [SubscriptionStatus::Expired, SubscriptionStatus::Suspended], true)) {
            return true;
        }
        $end = self::end($row);

        return $end !== null && $end->lessThanOrEqualTo(Carbon::now());
    }

    /**
     * The calendar days from today to the last covered day (the local date of the stored end less one
     * second), in the company's time zone, never below 0; null when the row has no end. A caller that
     * holds the company passes its time zone, saving a read.
     */
    public function daysLeft(Subscription $s, ?string $timezone = null): ?int
    {
        $end = self::end($s);
        if ($end === null) {
            return null;
        }
        $timezone ??= Tenant::query()->whereKey($s->tenant_id)->value('timezone');
        $lastDay = $end->copy()->subSecond()->setTimezone($timezone)->startOfDay();
        $today = Carbon::now($timezone)->startOfDay();

        return max(0, (int) $today->diffInDays($lastDay, false));
    }

    /** The stored end of the row's own state: the trial's for a trial, the period's otherwise. */
    private static function end(Subscription $s): ?Carbon
    {
        return $s->status === SubscriptionStatus::Trial ? $s->trial_ends_at : ($s->current_period_ends_at ?? $s->trial_ends_at);
    }
}

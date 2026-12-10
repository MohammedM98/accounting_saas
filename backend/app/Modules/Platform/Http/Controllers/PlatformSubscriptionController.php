<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Models\Tenant;
use App\Modules\Platform\Http\Requests\ExtendTrialRequest;
use App\Modules\Platform\Http\Requests\RecordPeriodRequest;
use App\Modules\Platform\Http\Requests\SuspendRequest;
use App\Modules\Platform\Http\Resources\PlatformSubscriptionResource;
use App\Modules\Platform\Services\SubscriptionService;

/** The platform owner's subscription actions on one company (S5-06): a paid period, a longer trial, a suspension. */
final class PlatformSubscriptionController extends Controller
{
    public function __construct(private readonly SubscriptionService $subscriptions) {}

    public function store(RecordPeriodRequest $request, Tenant $company): PlatformSubscriptionResource
    {
        $this->authorize('platform');
        /** @var array{plan_id: int, billing_cycle: string, starts_at?: string|null, current_period_ends_at: string, notes?: string|null} $data */
        $data = $request->validated();

        return new PlatformSubscriptionResource($this->subscriptions->recordPaidPeriod($company, $data));
    }

    public function extendTrial(ExtendTrialRequest $request, Tenant $company): PlatformSubscriptionResource
    {
        $this->authorize('platform');
        /** @var string $endsAt */
        $endsAt = $request->validated('trial_ends_at');

        return new PlatformSubscriptionResource($this->subscriptions->extendTrial($company, $endsAt));
    }

    public function suspend(SuspendRequest $request, Tenant $company): PlatformSubscriptionResource
    {
        $this->authorize('platform');
        /** @var string|null $notes */
        $notes = $request->validated('notes');

        return new PlatformSubscriptionResource($this->subscriptions->suspend($company, $notes));
    }
}

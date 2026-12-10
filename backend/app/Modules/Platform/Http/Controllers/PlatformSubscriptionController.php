<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Models\Tenant;
use App\Modules\Platform\Http\Requests\ExtendTrialRequest;
use App\Modules\Platform\Http\Requests\RecordPeriodRequest;
use App\Modules\Platform\Http\Requests\SuspendRequest;
use App\Modules\Platform\Http\Resources\PlatformCompanyDetailResource;
use App\Modules\Platform\Models\Subscription;
use App\Modules\Platform\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;

/** The platform owner's subscription actions on one company (S5-06): a paid period, a longer trial, a suspension. */
final class PlatformSubscriptionController extends Controller
{
    public function __construct(private readonly SubscriptionService $subscriptions) {}

    public function store(RecordPeriodRequest $request, int $id): JsonResponse
    {
        /** @var array{plan_id: int, billing_cycle: string, starts_at?: string|null, current_period_ends_at: string, notes?: string|null} $data */
        $data = $request->validated();

        return self::answer($this->subscriptions->recordPaidPeriod(Tenant::query()->findOrFail($id), $data), 201);
    }

    public function extendTrial(ExtendTrialRequest $request, int $id): JsonResponse
    {
        return self::answer($this->subscriptions->extendTrial(Tenant::query()->findOrFail($id), $request->string('trial_ends_at')->value()), 201);
    }

    public function suspend(SuspendRequest $request, int $id): JsonResponse
    {
        /** @var string|null $notes */
        $notes = $request->validated('notes');

        return self::answer($this->subscriptions->suspend(Tenant::query()->findOrFail($id), $notes), 200);
    }

    private static function answer(Subscription $row, int $status): JsonResponse
    {
        return response()->json(['data' => PlatformCompanyDetailResource::subscription($row)], $status);
    }
}

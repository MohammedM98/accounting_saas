<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Requests\ListPeriodsRequest;
use App\Modules\Accounting\Http\Resources\PeriodResource;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Services\PeriodLockService;
use App\Modules\Core\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The periods of S2-04: one year's periods in order on periods.manage, each with its drafts_count;
 * lock and unlock on periods.lock (V-06). Another company's period is a 404 (route binding in the company).
 */
final class PeriodController extends Controller
{
    public function index(ListPeriodsRequest $request, PeriodLockService $periods): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Period::class);

        return PeriodResource::collection($periods->list($request->integer('filter.fiscal_year_id')));
    }

    public function lock(Period $period, #[CurrentUser] User $user, PeriodLockService $periods): PeriodResource
    {
        $this->authorize('lock', $period);

        return new PeriodResource($periods->lock($period, $user));
    }

    public function unlock(Period $period, PeriodLockService $periods): PeriodResource
    {
        $this->authorize('lock', $period);

        return new PeriodResource($periods->unlock($period));
    }
}

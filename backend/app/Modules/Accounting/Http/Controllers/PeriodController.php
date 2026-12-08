<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Requests\ListPeriodsRequest;
use App\Modules\Accounting\Http\Resources\PeriodResource;
use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Queries\PeriodDrafts;
use App\Modules\Accounting\Services\PeriodLockService;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The periods of S2-04: one year's periods in order on periods.manage, each with its drafts_count;
 * lock and unlock on periods.lock (V-06). Another company's period is a 404 (route binding in the company).
 */
final class PeriodController extends Controller
{
    public function index(ListPeriodsRequest $request, PeriodDrafts $drafts): JsonResource
    {
        $this->authorize('viewAny', Period::class);

        $periods = Period::query()->with('locker:id,name')->where('fiscal_year_id', $request->integer('filter.fiscal_year_id'))->orderBy('number')->get();

        return new JsonResource($periods->map(fn (Period $period) => new PeriodResource($period, $drafts->count($period)))->all());
    }

    public function lock(Period $period, PeriodLockService $locks, PeriodDrafts $drafts): PeriodResource
    {
        $this->authorize('lock', $period);
        $period = $locks->lock($period);

        return new PeriodResource($period, $drafts->count($period));
    }

    public function unlock(Period $period, PeriodLockService $locks, PeriodDrafts $drafts): PeriodResource
    {
        $this->authorize('lock', $period);
        $period = $locks->unlock($period);

        return new PeriodResource($period, $drafts->count($period));
    }
}

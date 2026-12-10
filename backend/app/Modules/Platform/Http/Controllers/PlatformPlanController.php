<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Platform\Http\Requests\PlanRequest;
use App\Modules\Platform\Http\Resources\PlanResource;
use App\Modules\Platform\Models\Plan;
use App\Modules\Platform\Queries\PlanList;
use App\Modules\Platform\Services\PlanService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/** The platform owner's plans (S5-07): the list, a new plan, a change, switch off and on, delete. */
final class PlatformPlanController extends Controller
{
    public function __construct(private readonly PlanService $plans, private readonly PlanList $list) {}

    public function index(PlanRequest $request): AnonymousResourceCollection
    {
        $this->authorize('platform');

        $filters = $request->filters();
        $page = $this->list->page($filters);

        return PlanResource::collection($page['rows'])->additional(['meta' => [
            'page' => $filters['page'], 'per_page' => $filters['per_page'], 'total' => $page['total'],
        ]]);
    }

    public function store(PlanRequest $request): PlanResource
    {
        $this->authorize('platform');

        return $this->answer($this->plans->create($request->plan()));
    }

    public function update(PlanRequest $request, Plan $plan): PlanResource
    {
        $this->authorize('platform');
        $changed = $this->plans->update($plan, $request->plan());

        return $this->answer($changed['plan'])->withOverLimitCount($changed['over_limit_count']);
    }

    public function deactivate(Plan $plan): PlanResource
    {
        $this->authorize('platform');

        return $this->answer($this->plans->deactivate($plan));
    }

    public function activate(Plan $plan): PlanResource
    {
        $this->authorize('platform');

        return $this->answer($this->plans->activate($plan));
    }

    public function destroy(Plan $plan): JsonResource
    {
        $this->authorize('platform');
        $this->plans->delete($plan);

        return new JsonResource(['deleted' => true]);
    }

    /** The plan as the list shows it, with its subscriptions_count (201 when it was just created). */
    private function answer(Plan $plan): PlanResource
    {
        $row = $this->list->one($plan->id);
        $row->wasRecentlyCreated = $plan->wasRecentlyCreated;

        return new PlanResource($row);
    }
}

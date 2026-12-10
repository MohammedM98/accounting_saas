<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Requests\ListCostCentersRequest;
use App\Modules\Accounting\Http\Requests\StoreCostCenterRequest;
use App\Modules\Accounting\Http\Requests\UpdateCostCenterRequest;
use App\Modules\Accounting\Http\Resources\AccountDeletedResource;
use App\Modules\Accounting\Http\Resources\CostCenterResource;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Queries\CostCenterTree;
use App\Modules\Accounting\Services\CostCenterService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The cost centers of S2-08. The list and one center answer cost-centers.manage and the pickers'
 * abilities; the writes need cost-centers.manage and answer the center as the show route does.
 * Another company's center is a 404 (route binding in the company).
 */
final class CostCenterController extends Controller
{
    public function index(ListCostCentersRequest $request, CostCenterTree $tree): AnonymousResourceCollection
    {
        $this->authorize('viewAny', CostCenter::class);

        $page = $tree->page($request->validated());

        return CostCenterResource::collection($page->items())->additional(['meta' => ['page' => $page->currentPage(),
            'per_page' => $page->perPage(), 'total' => $page->total()]]);
    }

    public function show(CostCenter $costCenter): CostCenterResource
    {
        $this->authorize('view', $costCenter);

        return self::answer($costCenter);
    }

    public function store(StoreCostCenterRequest $request, CostCenterService $centers): CostCenterResource
    {
        $this->authorize('manage', CostCenter::class);

        return self::answer($centers->create($request->validated()));
    }

    public function update(UpdateCostCenterRequest $request, CostCenter $costCenter, CostCenterService $centers): CostCenterResource
    {
        $this->authorize('manage', $costCenter);

        return self::answer($centers->update($costCenter, $request->validated()));
    }

    public function deactivate(CostCenter $costCenter, CostCenterService $centers): CostCenterResource
    {
        $this->authorize('manage', $costCenter);

        return self::answer($centers->deactivate($costCenter));
    }

    public function activate(CostCenter $costCenter, CostCenterService $centers): CostCenterResource
    {
        $this->authorize('manage', $costCenter);

        return self::answer($centers->activate($costCenter));
    }

    public function destroy(CostCenter $costCenter, CostCenterService $centers): AccountDeletedResource
    {
        $this->authorize('manage', $costCenter);
        $centers->delete($costCenter);

        return new AccountDeletedResource(null);
    }

    /** The center as GET /api/v1/cost-centers/{id} answers it (201 when it was just created). */
    private static function answer(CostCenter $center): CostCenterResource
    {
        return new CostCenterResource($center->load('parent')->loadCount('children'));
    }
}

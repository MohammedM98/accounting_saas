<?php

namespace App\Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\Requests\ListBranchesRequest;
use App\Modules\Core\Http\Requests\StoreBranchRequest;
use App\Modules\Core\Http\Requests\UpdateBranchRequest;
use App\Modules\Core\Http\Resources\BranchDeletedResource;
use App\Modules\Core\Http\Resources\BranchResource;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Services\BranchService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The branches of S1-11: every user of the company lists them, the owner writes them
 * (branches.manage). Another company's branch is a 404 (route binding in the company).
 */
final class BranchController extends Controller
{
    public function index(ListBranchesRequest $request, BranchService $branches): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Branch::class);

        $page = $branches->list($request->validated(), $request->activeOnly());

        return BranchResource::collection($page->items())
            ->additional(['meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]]);
    }

    public function store(StoreBranchRequest $request, BranchService $branches): BranchResource
    {
        $this->authorize('manage', Branch::class);

        return new BranchResource($branches->create($request->validated()));
    }

    public function update(UpdateBranchRequest $request, Branch $branch, BranchService $branches): BranchResource
    {
        $this->authorize('manage', $branch);

        return new BranchResource($branches->update($branch, $request->validated()));
    }

    public function makeDefault(Branch $branch, BranchService $branches): BranchResource
    {
        $this->authorize('manage', $branch);

        return new BranchResource($branches->makeDefault($branch));
    }

    public function deactivate(Branch $branch, BranchService $branches): BranchResource
    {
        $this->authorize('manage', $branch);

        return new BranchResource($branches->deactivate($branch));
    }

    public function activate(Branch $branch, BranchService $branches): BranchResource
    {
        $this->authorize('manage', $branch);

        return new BranchResource($branches->activate($branch));
    }

    public function destroy(Branch $branch, BranchService $branches): BranchDeletedResource
    {
        $this->authorize('manage', $branch);
        $branches->delete($branch);

        return new BranchDeletedResource(null);
    }
}

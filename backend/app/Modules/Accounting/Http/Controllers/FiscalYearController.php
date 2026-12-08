<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Requests\ListFiscalYearsRequest;
use App\Modules\Accounting\Http\Requests\StoreFiscalYearRequest;
use App\Modules\Accounting\Http\Resources\FiscalYearResource;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Services\FiscalYearService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The fiscal years of S2-04: listed by every user of the company with the new-year dialog's defaults
 * (meta.next_year, decision 82), created and deleted on periods.manage. Another company's year is a
 * 404 (route binding in the company).
 */
final class FiscalYearController extends Controller
{
    public function index(ListFiscalYearsRequest $request, FiscalYearService $years): AnonymousResourceCollection
    {
        $this->authorize('viewAny', FiscalYear::class);

        $page = $years->list($request->validated());

        return FiscalYearResource::collection($page->items())->additional(['meta' => ['page' => $page->currentPage(),
            'per_page' => $page->perPage(), 'total' => $page->total(), 'next_year' => $years->nextYear()]]);
    }

    public function store(StoreFiscalYearRequest $request, FiscalYearService $years): FiscalYearResource
    {
        $this->authorize('manage', FiscalYear::class);

        return new FiscalYearResource($years->create($request->validated()));
    }

    public function destroy(FiscalYear $fiscalYear, FiscalYearService $years): JsonResource
    {
        $this->authorize('manage', $fiscalYear);
        $years->delete($fiscalYear);

        return new JsonResource(['deleted' => true]);
    }
}

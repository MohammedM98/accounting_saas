<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Requests\ListTaxesRequest;
use App\Modules\Accounting\Http\Requests\SaveTaxRequest;
use App\Modules\Accounting\Http\Resources\AccountDeletedResource;
use App\Modules\Accounting\Http\Resources\TaxResource;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Accounting\Queries\TaxList;
use App\Modules\Accounting\Services\TaxService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The taxes of S3-03. The list answers taxes.manage and the pickers' abilities; the writes need
 * taxes.manage and answer the tax as the list shows it. Another company's tax is a 404 (route
 * binding in the company).
 */
final class TaxController extends Controller
{
    public function index(ListTaxesRequest $request, TaxList $list): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Tax::class);

        $page = $list->page($request->validated());

        return TaxResource::collection($page->items())->additional(['meta' => ['page' => $page->currentPage(),
            'per_page' => $page->perPage(), 'total' => $page->total()]]);
    }

    public function store(SaveTaxRequest $request, TaxService $taxes): TaxResource
    {
        $this->authorize('manage', Tax::class);

        return self::answer($taxes->create($request->validated()));
    }

    public function update(SaveTaxRequest $request, Tax $tax, TaxService $taxes): TaxResource
    {
        $this->authorize('manage', $tax);

        return self::answer($taxes->update($tax, $request->validated()));
    }

    public function deactivate(Tax $tax, TaxService $taxes): TaxResource
    {
        $this->authorize('manage', $tax);

        return self::answer($taxes->deactivate($tax));
    }

    public function activate(Tax $tax, TaxService $taxes): TaxResource
    {
        $this->authorize('manage', $tax);

        return self::answer($taxes->activate($tax));
    }

    public function destroy(Tax $tax, TaxService $taxes): AccountDeletedResource
    {
        $this->authorize('manage', $tax);
        $taxes->delete($tax);

        return new AccountDeletedResource(null);
    }

    /** The tax as the list shows it (201 when it was just created). */
    private static function answer(Tax $tax): TaxResource
    {
        TaxList::markDefaults([$tax]);

        return new TaxResource($tax);
    }
}

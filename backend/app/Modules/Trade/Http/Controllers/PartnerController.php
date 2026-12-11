<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Resources\AccountDeletedResource;
use App\Modules\Trade\Http\Requests\ListPartnersRequest;
use App\Modules\Trade\Http\Requests\SavePartnerRequest;
use App\Modules\Trade\Http\Resources\PartnerListResource;
use App\Modules\Trade\Http\Resources\PartnerResource;
use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Queries\PartnerBalances;
use App\Modules\Trade\Queries\PartnerList;
use App\Modules\Trade\Services\PartnerService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The parties of S3-01 and S3-02: the list (with its balances and strip) and one party read on
 * partners.view, the writes on partners.manage; each write answers the party as S3-02 reads it.
 * Another company's party is a 404 (route binding in the company).
 */
final class PartnerController extends Controller
{
    public function index(ListPartnersRequest $request, PartnerList $list, PartnerBalances $balances): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Partner::class);
        $filters = $request->filters();
        $page = $list->page($filters);

        // The strip only with the balances: the pickers ask for neither and do not pay for the company's ledger on each search.
        return PartnerListResource::collection($page->items())->additional(['meta' => ['page' => $page->currentPage(),
            'per_page' => $page->perPage(), 'total' => $page->total(), 'currency_code' => $list->currencyCode(),
            ...($filters['include_balance'] ? ['stats' => $balances->stats($filters)] : [])]]);
    }

    public function show(Partner $partner): PartnerResource
    {
        $this->authorize('view', $partner);

        return new PartnerResource($partner);
    }

    public function store(SavePartnerRequest $request, PartnerService $partners): PartnerResource
    {
        $this->authorize('manage', Partner::class);

        return new PartnerResource($partners->create($request->validated()));
    }

    public function update(SavePartnerRequest $request, Partner $partner, PartnerService $partners): PartnerResource
    {
        $this->authorize('manage', $partner);

        return new PartnerResource($partners->update($partner, $request->validated()));
    }

    public function deactivate(Partner $partner, PartnerService $partners): PartnerResource
    {
        $this->authorize('manage', $partner);

        return new PartnerResource($partners->deactivate($partner));
    }

    public function activate(Partner $partner, PartnerService $partners): PartnerResource
    {
        $this->authorize('manage', $partner);

        return new PartnerResource($partners->activate($partner));
    }

    public function destroy(Partner $partner, PartnerService $partners): AccountDeletedResource
    {
        $this->authorize('manage', $partner);
        $partners->delete($partner);

        return new AccountDeletedResource(null);
    }
}

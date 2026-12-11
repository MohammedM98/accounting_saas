<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Resources\AccountDeletedResource;
use App\Modules\Trade\Http\Requests\SavePartnerRequest;
use App\Modules\Trade\Http\Resources\PartnerResource;
use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Services\PartnerService;

/**
 * The writes of the parties of S3-01 and S3-02, on partners.manage; each answers the party as S3-02
 * reads it. Another company's party is a 404 (route binding in the company).
 */
final class PartnerController extends Controller
{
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

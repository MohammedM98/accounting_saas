<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Models\Tenant;
use App\Modules\Platform\Http\Requests\BlockRequest;
use App\Modules\Platform\Http\Resources\PlatformCompanyStatusResource;
use App\Modules\Platform\Services\CompanyBlockService;

/** The platform owner blocks or unblocks a company (S5-06), its name typed again. */
final class PlatformBlockController extends Controller
{
    public function __construct(private readonly CompanyBlockService $blocks) {}

    public function block(BlockRequest $request, Tenant $company): PlatformCompanyStatusResource
    {
        $this->authorize('platform');
        /** @var string $name */
        $name = $request->validated('confirm_name');

        return new PlatformCompanyStatusResource($this->blocks->block($company, $name));
    }

    public function unblock(BlockRequest $request, Tenant $company): PlatformCompanyStatusResource
    {
        $this->authorize('platform');
        /** @var string $name */
        $name = $request->validated('confirm_name');

        return new PlatformCompanyStatusResource($this->blocks->unblock($company, $name));
    }
}

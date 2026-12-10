<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Platform\Http\Resources\PlatformDashboardResource;
use App\Modules\Platform\Queries\PlatformDashboardQuery;

/** The platform owner's dashboard (S5-04): GET /api/v1/platform/dashboard. */
final class PlatformDashboardController extends Controller
{
    public function show(PlatformDashboardQuery $query): PlatformDashboardResource
    {
        $this->authorize('platform');

        return new PlatformDashboardResource($query->run());
    }
}

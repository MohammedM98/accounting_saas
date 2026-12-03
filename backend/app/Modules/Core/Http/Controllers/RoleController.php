<?php

namespace App\Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\Resources\RoleResource;
use App\Modules\Core\Models\Role;
use App\Modules\Core\Services\CompanyRoles;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** GET /api/v1/roles (S1-10): the company's four roles, read-only. Not paged: there are always four. */
final class RoleController extends Controller
{
    public function index(CompanyRoles $roles): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Role::class);

        return RoleResource::collection($roles->list());
    }
}

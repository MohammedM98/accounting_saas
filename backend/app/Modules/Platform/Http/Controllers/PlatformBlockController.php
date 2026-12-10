<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Models\Tenant;
use App\Modules\Platform\Http\Requests\BlockRequest;
use App\Modules\Platform\Services\CompanyBlockService;
use Illuminate\Http\JsonResponse;

/** The platform owner blocks or unblocks a company (S5-06), its name typed again; answers its id and status. */
final class PlatformBlockController extends Controller
{
    public function __construct(private readonly CompanyBlockService $blocks) {}

    public function block(BlockRequest $request, int $id): JsonResponse
    {
        return self::answer($this->blocks->block(Tenant::query()->findOrFail($id), $request->string('confirm_name')->value()));
    }

    public function unblock(BlockRequest $request, int $id): JsonResponse
    {
        return self::answer($this->blocks->unblock(Tenant::query()->findOrFail($id), $request->string('confirm_name')->value()));
    }

    private static function answer(Tenant $tenant): JsonResponse
    {
        return response()->json(['data' => ['id' => $tenant->id, 'status' => $tenant->status->value]]);
    }
}

<?php

namespace App\Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\Requests\UploadLogoRequest;
use App\Modules\Core\Http\Resources\LogoResource;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Services\LogoService;
use Illuminate\Http\Response;

/**
 * The company logo of S1-12: the owner uploads and removes it (settings.manage); every user of the
 * company reads it, since every printed document carries it (decision 45; screens S1, point 19).
 */
final class LogoController extends Controller
{
    public function store(UploadLogoRequest $request, LogoService $logo): LogoResource
    {
        $this->authorize('manage', TenantSetting::class);

        return new LogoResource($logo->store($request->logo()));
    }

    public function show(LogoService $logo): Response
    {
        $this->authorize('viewLogo', TenantSetting::class);

        return $logo->stream();
    }

    public function destroy(LogoService $logo): LogoResource
    {
        $this->authorize('manage', TenantSetting::class);
        $logo->delete();

        return new LogoResource(null);
    }
}

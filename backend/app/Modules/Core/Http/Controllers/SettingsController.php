<?php

namespace App\Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\Requests\UpdateSettingsRequest;
use App\Modules\Core\Http\Resources\SettingsResource;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Services\SettingsService;

/** GET and PUT /api/v1/settings (S1-12 part 5). */
final class SettingsController extends Controller
{
    public function show(SettingsService $settings): SettingsResource
    {
        $this->authorize('manage', TenantSetting::class);

        return new SettingsResource($settings->read());
    }

    public function update(UpdateSettingsRequest $request, SettingsService $settings): SettingsResource
    {
        $this->authorize('manage', TenantSetting::class);

        /** @var array{company?: array<string, mixed>, settings?: array<string, mixed>} $data */
        $data = $request->validated();

        return new SettingsResource($settings->update($data));
    }
}

<?php

namespace App\Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\Requests\CurrentPasswordRequest;
use App\Modules\Core\Http\Requests\DisableTwoFactorRequest;
use App\Modules\Core\Http\Requests\TwoFactorCodeRequest;
use App\Modules\Core\Http\Resources\RecoveryCodesResource;
use App\Modules\Core\Http\Resources\TwoFactorDisabledResource;
use App\Modules\Core\Http\Resources\TwoFactorSetupResource;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\TwoFactorService;
use Illuminate\Container\Attributes\CurrentUser;

/** The two-factor tab of S1-07, on the signed-in user's own account (every user, the platform owner too). */
final class TwoFactorController extends Controller
{
    public function store(CurrentPasswordRequest $request, #[CurrentUser] User $user, TwoFactorService $twoFactor): TwoFactorSetupResource
    {
        return new TwoFactorSetupResource($twoFactor->start($user));
    }

    public function confirm(TwoFactorCodeRequest $request, #[CurrentUser] User $user, TwoFactorService $twoFactor): RecoveryCodesResource
    {
        return new RecoveryCodesResource($twoFactor->confirm($user, $request->string('code')->toString()));
    }

    public function recoveryCodes(CurrentPasswordRequest $request, #[CurrentUser] User $user, TwoFactorService $twoFactor): RecoveryCodesResource
    {
        return new RecoveryCodesResource($twoFactor->regenerate($user));
    }

    public function destroy(DisableTwoFactorRequest $request, #[CurrentUser] User $user, TwoFactorService $twoFactor): TwoFactorDisabledResource
    {
        $twoFactor->disable($user);

        return new TwoFactorDisabledResource(null);
    }
}

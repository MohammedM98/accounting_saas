<?php

namespace App\Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\Requests\TwoFactorCodeRequest;
use App\Modules\Core\Http\Resources\SignedInResource;
use App\Modules\Core\Services\SignInService;

/** POST /api/v1/two-factor-challenge (S1-05): public (SB-01), with the pending sign-in of POST /api/v1/login. */
final class TwoFactorChallengeController extends Controller
{
    public function __invoke(TwoFactorCodeRequest $request, SignInService $signIn): SignedInResource
    {
        // A recovery code, when one is sent, is the one checked.
        $recovery = $request->input('recovery_code');
        $code = $request->input('code');
        $signIn->challenge(is_string($recovery) || ! is_string($code) ? null : $code, is_string($recovery) ? $recovery : null);

        return new SignedInResource(null);
    }
}

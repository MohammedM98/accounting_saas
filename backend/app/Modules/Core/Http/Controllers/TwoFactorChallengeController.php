<?php

namespace App\Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\Requests\TwoFactorChallengeRequest;
use App\Modules\Core\Http\Resources\SignedInResource;
use App\Modules\Core\Services\SignInService;

/** POST /api/v1/two-factor-challenge (S1-05): public (SB-01), with the pending sign-in of POST /api/v1/login. */
final class TwoFactorChallengeController extends Controller
{
    public function __invoke(TwoFactorChallengeRequest $request, SignInService $signIn): SignedInResource
    {
        // A recovery code, when one is sent, is the one checked.
        $recovery = $request->validated('recovery_code');
        $signIn->challenge($recovery === null ? $request->validated('code') : null, $recovery);

        return new SignedInResource(null);
    }
}

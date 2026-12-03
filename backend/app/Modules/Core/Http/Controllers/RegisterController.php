<?php

namespace App\Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\Requests\RegisterRequest;
use App\Modules\Core\Http\Resources\RegisteredResource;
use App\Modules\Core\Services\RegistrationService;
use Illuminate\Support\Facades\Auth;

/** POST /api/v1/register (S1-02): registers the company and signs its owner in. */
final class RegisterController extends Controller
{
    public function __invoke(RegisterRequest $request, RegistrationService $registration): RegisteredResource
    {
        /** @var array<string, mixed> $company */
        $company = $request->validated('company');
        /** @var array<string, mixed> $user */
        $user = $request->validated('user');
        $owner = $registration->register($company, $user);

        // Signed in through the cookie session; a client that is not the frontend has no session.
        Auth::guard('web')->login($owner);
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        return new RegisteredResource($owner);
    }
}

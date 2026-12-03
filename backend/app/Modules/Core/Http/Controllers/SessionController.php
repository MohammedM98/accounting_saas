<?php

namespace App\Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\Requests\LoginRequest;
use App\Modules\Core\Http\Resources\SignedOutResource;
use App\Modules\Core\Http\Resources\SignInResource;
use App\Modules\Core\Services\SignInService;

/** POST /api/v1/login and POST /api/v1/logout (S1-01): the cookie session of Sanctum. */
final class SessionController extends Controller
{
    public function store(LoginRequest $request, SignInService $signIn): SignInResource
    {
        /** @var array{email: string, password: string, remember?: bool} $form */
        $form = $request->validated();

        return new SignInResource($signIn->attempt($form['email'], $form['password'], (bool) ($form['remember'] ?? false)));
    }

    public function destroy(SignInService $signIn): SignedOutResource
    {
        $signIn->signOut();

        return new SignedOutResource(null);
    }
}

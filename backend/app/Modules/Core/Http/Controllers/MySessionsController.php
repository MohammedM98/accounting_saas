<?php

namespace App\Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\Resources\SessionEndedResource;
use App\Modules\Core\Http\Resources\SessionResource;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\SessionTerminator;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** The sessions tab of S1-07: the signed-in user's own sessions, known by the hash of their id. */
final class MySessionsController extends Controller
{
    public function index(#[CurrentUser] User $user, SessionTerminator $sessions): AnonymousResourceCollection
    {
        return SessionResource::collection($sessions->list($user, SessionTerminator::currentId()));
    }

    public function destroy(#[CurrentUser] User $user, SessionTerminator $sessions, string $id): SessionEndedResource
    {
        $sessions->end($user, $id, SessionTerminator::currentId());

        return new SessionEndedResource(null);
    }

    public function destroyOthers(#[CurrentUser] User $user, SessionTerminator $sessions): SessionEndedResource
    {
        $current = SessionTerminator::currentId();
        $current !== null ? $sessions->endOthers($user, $current) : $sessions->endAll($user);

        return new SessionEndedResource(null);
    }
}

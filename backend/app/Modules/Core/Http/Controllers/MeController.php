<?php

namespace App\Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\Resources\MeResource;
use App\Modules\Core\Models\User;
use Illuminate\Container\Attributes\CurrentUser;

/** GET /api/v1/me (S1-06 part 5): the signed-in user, their company and what the shell needs. */
final class MeController extends Controller
{
    public function __invoke(#[CurrentUser] User $user): MeResource
    {
        return new MeResource($user);
    }
}

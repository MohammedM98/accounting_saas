<?php

namespace App\Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\Requests\ListUsersRequest;
use App\Modules\Core\Http\Requests\StoreUserRequest;
use App\Modules\Core\Http\Requests\UpdateUserRequest;
use App\Modules\Core\Http\Resources\UserNameResource;
use App\Modules\Core\Http\Resources\UserResource;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\UserService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The users of the company (S1-08, S1-09). There is no route that deletes a user: a user is
 * switched off (screens S1, point 10). Another company's user is a 404 (route binding in the company).
 */
final class UserController extends Controller
{
    public function index(ListUsersRequest $request, UserService $users): AnonymousResourceCollection
    {
        $this->authorize('viewAny', User::class);

        $page = $users->list($request->validated(), $request->namesOnly());
        $rows = $request->namesOnly() ? UserNameResource::collection($page->items()) : UserResource::collection($page->items());

        return $rows->additional(['meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]]);
    }

    public function show(User $user): UserResource
    {
        $this->authorize('manage', $user);

        return new UserResource($user->load(['role', 'branch']));
    }

    public function store(StoreUserRequest $request, UserService $users): UserResource
    {
        $this->authorize('manage', User::class);

        return new UserResource($users->create($request->validated()));
    }

    public function update(UpdateUserRequest $request, User $user, UserService $users): UserResource
    {
        $this->authorize('manage', $user);

        return new UserResource($users->update($user, $request->validated()));
    }

    public function deactivate(User $user, UserService $users): UserResource
    {
        $this->authorize('manage', $user);

        return new UserResource($users->deactivate($user));
    }

    public function activate(User $user, UserService $users): UserResource
    {
        $this->authorize('manage', $user);

        return new UserResource($users->activate($user));
    }

    public function resetTwoFactor(User $user, UserService $users): UserResource
    {
        $this->authorize('manage', $user);

        return new UserResource($users->resetTwoFactor($user));
    }
}

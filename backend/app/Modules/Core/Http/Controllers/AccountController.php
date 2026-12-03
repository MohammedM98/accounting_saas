<?php

namespace App\Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\Requests\ChangePasswordRequest;
use App\Modules\Core\Http\Requests\UpdateProfileRequest;
use App\Modules\Core\Http\Resources\MeResource;
use App\Modules\Core\Http\Resources\PasswordChangedResource;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\AccountService;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Resources\Json\JsonResource;

/** The profile and password tabs of S1-07, on the signed-in user's own account (every user, the platform owner too). */
final class AccountController extends Controller
{
    /** PUT /api/v1/me: the answer is the user object of GET /api/v1/me. */
    public function update(UpdateProfileRequest $request, #[CurrentUser] User $user, AccountService $account): JsonResource
    {
        /** @var array{name: string, phone?: ?string} $data */
        $data = $request->validated();

        return new JsonResource(MeResource::userOf($account->updateProfile($user, $data)));
    }

    public function password(ChangePasswordRequest $request, #[CurrentUser] User $user, AccountService $account): PasswordChangedResource
    {
        $account->changePassword($user, $request->string('password')->toString());

        return new PasswordChangedResource(null);
    }
}

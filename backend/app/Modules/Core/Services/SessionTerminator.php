<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ends a user's sessions (SB-07): deletes their rows of `sessions` (SESSION_DRIVER=database) and
 * replaces their remember token, so a remember-me cookie of an ended session signs nobody back in.
 * Laravel keeps one remember token per user, so every remembered device signs in again once its own
 * session ends; the current browser, when it was remembered, gets a fresh cookie.
 */
final class SessionTerminator
{
    public function endAll(User $user): void
    {
        $this->sessionsOf($user)->delete();
        $this->replaceRememberToken($user);
    }

    /**
     * Every session of $user but $currentId, the one making the request. The guard then holds this
     * $user, so the session keeps the hash of a password just changed (Sanctum's AuthenticateSession).
     */
    public function endOthers(User $user, string $currentId): void
    {
        $this->sessionsOf($user)->where('id', '!=', $currentId)->delete();
        $token = $this->replaceRememberToken($user);

        $guard = Auth::guard('web');
        if ($guard->id() !== $user->id) {
            return;
        }
        $guard->setUser($user);
        $jar = $guard->getCookieJar();
        if ($guard->getRequest()->cookies->has($guard->getRecallerName())) {
            $jar->queue($jar->forever($guard->getRecallerName(),
                $user->id.'|'.$token.'|'.$guard->hashPasswordForCookie($user->getAuthPassword())));
        }
    }

    /** The table has no tenant_id: its rows are reached by the id of a user already read in its company, or by the user's own id. */
    private function sessionsOf(User $user): Builder
    {
        return DB::table('sessions')->where('user_id', $user->id);
    }

    /** Written by the user's own id, as SignInService writes it, without touching updated_at. */
    private function replaceRememberToken(User $user): string
    {
        $token = Str::random(60);
        User::withoutTimestamps(fn () => User::forSignIn()->whereKey($user->id)->update(['remember_token' => $token]));
        $user->setRememberToken($token);

        return $token;
    }
}

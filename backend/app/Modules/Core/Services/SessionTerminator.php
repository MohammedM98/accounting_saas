<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Models\User;
use App\Support\Exceptions\ApiException;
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
    public const LIST_LIMIT = 50;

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
        $this->keepCurrent($user, $this->replaceRememberToken($user));
    }

    /**
     * The session of $user whose hash is $hashedId, never $currentId, the one making the request
     * (S1-07): 404 not_found when the user has no such other session, whoever's it is.
     */
    public function end(User $user, string $hashedId, ?string $currentId): void
    {
        $id = $this->live($this->sessionsOf($user))->pluck('id')
            ->first(fn (string $id) => $id !== $currentId && hash_equals(self::hash($id), $hashedId));
        if ($id === null) {
            throw new ApiException('not_found', 404);
        }
        $this->sessionsOf($user)->where('id', $id)->delete();
        $this->keepCurrent($user, $this->replaceRememberToken($user));
    }

    /**
     * The user's live sessions for S1-07, the current one first, then newest activity first, at most 50; each id is its hash, so the
     * session id itself never leaves the server (screens S1, point 16).
     *
     * @return list<array{id: string, user_agent: ?string, ip_address: ?string, last_activity: int, is_current: bool}>
     */
    public function list(User $user, ?string $currentId): array
    {
        // The current session first, whatever its stored activity, so it is never cut by the limit.
        $rows = $this->live($this->sessionsOf($user))->orderByRaw('id = ? desc', [(string) $currentId])->orderByDesc('last_activity')->orderBy('id')->limit(self::LIST_LIMIT)
            ->get(['id', 'user_agent', 'ip_address', 'last_activity']);

        return array_values($rows->map(fn (object $row) => [
            'id' => self::hash($row->id),
            'user_agent' => is_string($row->user_agent) ? $row->user_agent : null,
            'ip_address' => is_string($row->ip_address) ? $row->ip_address : null,
            'last_activity' => (int) $row->last_activity,
            'is_current' => $row->id === $currentId,
        ])->all());
    }

    /** The session of this request; none for a client without the cookie session. */
    public static function currentId(): ?string
    {
        return request()->hasSession() ? request()->session()->getId() : null;
    }

    /** What a session is known by outside the server: the HMAC-SHA256 of its id with the app key. */
    public static function hash(string $sessionId): string
    {
        return hash_hmac('sha256', $sessionId, (string) config('app.key'));
    }

    /** The current browser, when it is $user's, keeps its session and, when remembered, gets a cookie of the new $token. */
    private function keepCurrent(User $user, string $token): void
    {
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

    /** Only sessions within their lifetime: an expired row stays until Laravel's cleanup lottery, but signs nobody in. */
    private function live(Builder $sessions): Builder
    {
        return $sessions->where('last_activity', '>=', now()->subMinutes((int) config('session.lifetime'))->getTimestamp());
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

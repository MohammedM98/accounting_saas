<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Enums\TenantStatus;
use App\Modules\Core\Models\User;
use App\Support\Exceptions\ApiException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Sign-in and sign-out with the cookie session (S1-01, SB-07). The user is read before the company
 * is known, so through User::forSignIn(), and every write goes by the user's own id (the platform
 * owner has no company). Five failures in a row lock the user for 15 minutes; a lock is refused
 * before the password is checked, so it neither counts nor lengthens.
 */
final class SignInService
{
    public const MAX_FAILURES = 5;

    public const LOCK_MINUTES = 15;

    /** A hash checked for an unknown email, so the answer takes as long as for a known one. */
    private static ?string $unknown = null;

    public function attempt(string $email, #[SensitiveParameter] string $password, bool $remember): SignInResult
    {
        $guard = $this->guard();

        // The lock is read, the password checked and the failure counted under the user's row lock,
        // so tries sent at the same moment are taken one after the other and none skips the lock.
        $outcome = 'wrong';
        $user = DB::transaction(function () use ($email, $password, $guard, &$outcome): ?User {
            $user = User::forSignIn()->where('email', Str::lower($email))->lockForUpdate()->first();
            if ($user === null) {
                return null; // checked against the dummy hash below, once no lock is held
            }
            if ($user->locked_until?->isFuture()) {
                $outcome = 'locked';
            } elseif ($guard->getProvider()->validateCredentials($user, ['password' => $password])) {
                $outcome = 'right';
            } else {
                $this->countFailure($user);
            }

            return $user;
        });
        if ($user === null) {
            // As slow as a known email. After the transaction: the empty read locked a gap of the email
            // index, which would keep a registration with a nearby email waiting while this hashes.
            Hash::check($password, self::$unknown ??= Hash::make(Str::random(40)));
        }

        if ($user?->locked_until !== null && $outcome === 'locked') {
            // 429 account_locked, with the seconds left in Retry-After, as a limiter answers.
            $seconds = (int) ceil(now()->diffInSeconds($user->locked_until, true));
            throw new HttpResponseException((new ApiException('account_locked', 429))->render()->header('Retry-After', (string) $seconds));
        }
        // After the right password, a switched-off user and a blocked company are refused without counting.
        if ($user === null || $outcome !== 'right' || ! $user->is_active) {
            throw $this->invalidCredentials();
        }
        if ($user->tenant_id !== null && $user->tenant()->first()?->status === TenantStatus::Suspended) {
            throw new ApiException('company_blocked', 403);
        }

        $this->writeOwnRow($user, ['failed_login_count' => 0, 'locked_until' => null, 'last_login_at' => now()]);
        $guard->getProvider()->rehashPasswordIfRequired($user, ['password' => $password]);
        $guard->login($user, $remember);
        if (! $remember) {
            // A remember-me cookie left by an earlier user of this browser must not sign them back in later.
            $guard->getCookieJar()->queue($guard->getCookieJar()->forget($guard->getRecallerName()));
        }
        if (request()->hasSession()) {
            request()->session()->regenerate();
        }

        return new SignInResult;
    }

    /** Ends the session: the user is signed out, the session's data and its CSRF token are replaced. */
    public function signOut(): void
    {
        $this->guard()->logout();
        if (request()->hasSession()) {
            request()->session()->invalidate();
            request()->session()->regenerateToken();
        }
    }

    /** One more failure in a row; from the fifth on, each one locks the user for 15 minutes from now. */
    private function countFailure(User $user): void
    {
        User::withoutTimestamps(fn () => User::forSignIn()->whereKey($user->id)->increment('failed_login_count'));
        User::withoutTimestamps(fn () => User::forSignIn()->whereKey($user->id)
            ->where('failed_login_count', '>=', self::MAX_FAILURES)
            ->update(['locked_until' => now()->addMinutes(self::LOCK_MINUTES)]));
    }

    /** @param  array<string, mixed>  $values  written to the user's own row, without touching updated_at */
    private function writeOwnRow(User $user, array $values): void
    {
        User::withoutTimestamps(fn () => User::forSignIn()->whereKey($user->id)->update($values));
    }

    private function invalidCredentials(): ApiException
    {
        return new ApiException('invalid_credentials', 422, ['email' => [__('errors.invalid_credentials', [], 'ar')]]);
    }

    private function guard(): SessionGuard
    {
        return Auth::guard('web');
    }
}

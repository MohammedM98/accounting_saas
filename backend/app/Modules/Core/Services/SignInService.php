<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Enums\TenantStatus;
use App\Modules\Core\Models\User;
use App\Support\Exceptions\ApiException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Auth;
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

    public function attempt(string $email, #[SensitiveParameter] string $password, bool $remember): SignInResult
    {
        $user = User::forSignIn()->where('email', Str::lower($email))->first();

        if ($user?->locked_until?->isFuture()) {
            // 429 account_locked, with the seconds left in Retry-After, as a limiter answers.
            $seconds = (int) ceil(now()->diffInSeconds($user->locked_until, true));
            throw new HttpResponseException((new ApiException('account_locked', 429))->render()->header('Retry-After', (string) $seconds));
        }

        $guard = $this->guard();
        if ($user === null || ! $guard->getProvider()->validateCredentials($user, ['password' => $password])) {
            if ($user !== null) {
                $this->countFailure($user);
            }
            throw $this->invalidCredentials();
        }

        // The password was right: a switched-off user and a blocked company are refused without counting.
        if (! $user->is_active) {
            throw $this->invalidCredentials();
        }
        if ($user->tenant_id !== null && $user->tenant()->first()?->status === TenantStatus::Suspended) {
            throw new ApiException('company_blocked', 403);
        }

        $this->writeOwnRow($user, ['failed_login_count' => 0, 'locked_until' => null, 'last_login_at' => now()]);
        $guard->getProvider()->rehashPasswordIfRequired($user, ['password' => $password]);
        $guard->login($user, $remember);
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

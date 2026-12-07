<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Enums\TenantStatus;
use App\Modules\Core\Models\User;
use App\Support\AuditLogger;
use App\Support\Exceptions\ApiException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Sign-in and sign-out with the cookie session (S1-01, S1-05, SB-07). The user is read before the
 * company is known, so through User::forSignIn(), and every write goes by the user's own id (the
 * platform owner has no company). Five failures in a row lock the user for 15 minutes; a lock is
 * refused before the password is checked, so it neither counts nor lengthens, and once it has ended
 * the count starts again from zero (decision 47). With two-factor on,
 * the right password keeps a pending sign-in in the session and the challenge finishes it; a wrong
 * code is a failure like a wrong password (decisions 49 and 53). Every refused attempt writes
 * login_failed, a finished sign-in login and a sign-out logout (SB-11, docs/packages/PK-03.md section 1).
 */
final class SignInService
{
    public const MAX_FAILURES = 5;

    public const LOCK_MINUTES = 15;

    /** The session key of the pending sign-in: id, remember choice, time and password fingerprint. */
    public const PENDING = 'two_factor_pending';

    public const PENDING_SECONDS = 300;

    /** A hash checked for an unknown email, so the answer takes as long as for a known one. */
    private static ?string $unknown = null;

    public function __construct(private readonly TwoFactorService $twoFactor, private readonly AuditLogger $audit) {}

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
            $this->audit->securityEvent('login_failed', null, ['email' => Str::lower($email)]);
        }

        if ($user !== null && $outcome === 'locked') {
            $this->refuseLocked($user);
        }
        // After the right password, a switched-off user and a blocked company are refused without counting.
        if ($user === null || $outcome !== 'right') {
            throw $this->invalidCredentials(); // logged above, or by countFailure
        }
        if (! $user->is_active) {
            $this->failed($user);
            throw $this->invalidCredentials();
        }
        if ($this->companyBlocked($user)) {
            $this->failed($user);
            throw new ApiException('company_blocked', 403);
        }

        $guard->getProvider()->rehashPasswordIfRequired($user, ['password' => $password]);
        if ($user->two_factor_confirmed_at !== null) {
            $this->keepPending($user, $remember);

            return new SignInResult(twoFactor: true);
        }
        $this->finish($user, $remember);

        return new SignInResult;
    }

    /**
     * The second step (S1-05): the pending sign-in of this session, finished with a code or a
     * recovery code. 401 when there is none, it is older than 5 minutes, or since the password step
     * the user was switched off, lost two-factor or had the password changed; then the lock, the
     * company, and the code, which counts as a failed sign-in when wrong.
     */
    public function challenge(#[SensitiveParameter] ?string $code, #[SensitiveParameter] ?string $recovery): void
    {
        if (! request()->hasSession()) {
            throw new ApiException('unauthenticated', 401);
        }
        $session = request()->session();
        $pending = $session->get(self::PENDING);
        if (! is_array($pending) || now()->getTimestamp() - (int) $pending['at'] > self::PENDING_SECONDS) {
            $session->forget(self::PENDING);
            throw new ApiException('unauthenticated', 401);
        }

        $outcome = 'wrong';
        $user = DB::transaction(function () use ($pending, $code, $recovery, &$outcome): ?User {
            $user = User::forSignIn()->whereKey($pending['id'])->lockForUpdate()->first();
            if ($user === null || ! $user->is_active || $user->two_factor_confirmed_at === null
                || ! hash_equals((string) $pending['password'], $this->fingerprint($user))) {
                $outcome = 'gone';
            } elseif ($user->locked_until?->isFuture()) {
                $outcome = 'locked';
            } elseif ($this->companyBlocked($user)) {
                $outcome = 'blocked';
            } elseif ($this->twoFactor->verify($user, $code, $recovery)) {
                $outcome = 'right';
            } else {
                $this->countFailure($user);
            }

            return $user;
        });

        if ($user === null || $outcome === 'gone') {
            if ($user !== null) {
                $this->failed($user); // switched off, two-factor or password changed since the password step
            }
            $session->forget(self::PENDING);
            throw new ApiException('unauthenticated', 401);
        }
        if ($outcome === 'blocked') {
            $this->failed($user);
            throw new ApiException('company_blocked', 403);
        }
        match ($outcome) {
            'locked' => $this->refuseLocked($user),
            'wrong' => throw TwoFactorService::invalid($recovery !== null ? 'recovery_code' : 'code'),
            default => null,
        };

        $this->finish($user, (bool) $pending['remember']);
    }

    /** Ends the session: the user is signed out, the session's data and its CSRF token are replaced. */
    public function signOut(): void
    {
        $user = $this->guard()->user();
        if ($user instanceof User) {
            $this->audit->securityEvent('logout', $user);
        }
        $this->guard()->logout();
        if (request()->hasSession()) {
            request()->session()->invalidate();
            request()->session()->regenerateToken();
        }
    }

    /**
     * The current password asked by the own-account routes (decision 54): refused with 429 while the
     * user is locked, and a wrong one counts as a failed sign-in, so a stolen session cannot guess it.
     */
    public function checkCurrentPassword(User $user, #[SensitiveParameter] string $password): bool
    {
        $locked = null;
        $right = DB::transaction(function () use ($user, $password, &$locked): bool {
            $row = User::forSignIn()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($row->locked_until?->isFuture()) {
                $locked = $row;

                return false;
            }
            if (Hash::check($password, $row->getAuthPassword())) {
                return true;
            }
            $this->countFailure($row);

            return false;
        });
        if ($locked !== null) {
            $this->refuseLocked($locked); // after the transaction, so its login_failed row stays
        }

        return $right;
    }

    /** Signs $user in: the counts reset, last_login_at written, the session regenerated. */
    private function finish(User $user, bool $remember): void
    {
        $guard = $this->guard();
        DB::transaction(function () use ($user): void {
            $this->writeOwnRow($user, ['failed_login_count' => 0, 'locked_until' => null, 'last_login_at' => now()]);
            // Committed with the counters before the session is started: a session store failing
            // after it leaves a login row for a sign-in whose password or code was right.
            $this->audit->securityEvent('login', $user);
        });
        $guard->login($user, $remember);
        if (! $remember) {
            // A remember-me cookie left by an earlier user of this browser must not sign them back in later.
            $guard->getCookieJar()->queue($guard->getCookieJar()->forget($guard->getRecallerName()));
        }
        if (request()->hasSession()) {
            // A pending sign-in left in this browser, of this user or another, ends with any sign-in.
            request()->session()->forget(self::PENDING);
            request()->session()->regenerate();
        }
    }

    /**
     * The right password with two-factor on: nobody is signed in, and the session, regenerated, keeps
     * who is waiting for the code. The failure count waits for the code (decision 53).
     */
    private function keepPending(User $user, bool $remember): void
    {
        $guard = $this->guard();
        // Whoever this browser was signed in as before, it is nobody now, with no remember-me cookie.
        $guard->getCookieJar()->queue($guard->getCookieJar()->forget($guard->getRecallerName()));
        if (! request()->hasSession()) {
            return; // a client without the cookie session cannot answer the challenge
        }
        $session = request()->session();
        $session->forget($guard->getName());
        $session->regenerate();
        $session->put(self::PENDING, ['id' => $user->id, 'remember' => $remember, 'at' => now()->getTimestamp(),
            'password' => $this->fingerprint($user)]);
    }

    /** A keyed hash of the password hash: it changes with the password, and the session holds no hash of it. */
    private function fingerprint(User $user): string
    {
        return hash_hmac('sha256', $user->getAuthPassword(), (string) config('app.key'));
    }

    private function companyBlocked(User $user): bool
    {
        return $user->tenant_id !== null && $user->tenant()->first()?->status === TenantStatus::Suspended;
    }

    /** 429 account_locked, with the seconds left in Retry-After, as a limiter answers; logged as login_failed. */
    private function refuseLocked(User $user): never
    {
        $this->failed($user);
        $seconds = (int) ceil(now()->diffInSeconds($user->locked_until, true));
        throw new HttpResponseException((new ApiException('account_locked', 429))->render()->header('Retry-After', (string) $seconds));
    }

    /**
     * One more failure in a row; from the fifth on, each one locks the user for 15 minutes from now.
     * $user is the row read under its lock: when a lock of it has ended, the count starts again from
     * zero, so one failure after a lock does not lock again (decision 47).
     */
    private function countFailure(User $user): void
    {
        if ($user->locked_until !== null && ! $user->locked_until->isFuture()) {
            $this->writeOwnRow($user, ['failed_login_count' => 0, 'locked_until' => null]);
        }
        User::withoutTimestamps(fn () => User::forSignIn()->whereKey($user->id)->increment('failed_login_count'));
        User::withoutTimestamps(fn () => User::forSignIn()->whereKey($user->id)
            ->where('failed_login_count', '>=', self::MAX_FAILURES)
            ->update(['locked_until' => now()->addMinutes(self::LOCK_MINUTES)]));
        $this->failed($user); // in the caller's transaction, which commits before the refusal is thrown
    }

    /** The login_failed row of a refused attempt of $user, with the email tried (their own). */
    private function failed(User $user): void
    {
        $this->audit->securityEvent('login_failed', $user, ['email' => $user->email]);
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

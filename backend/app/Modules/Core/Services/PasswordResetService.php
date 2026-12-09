<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Jobs\SendPasswordResetLink;
use App\Modules\Core\Models\User;
use App\Modules\Core\Notifications\ResetPassword;
use App\Support\AuditLogger;
use App\Support\Exceptions\ApiException;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Auth\Passwords\TokenRepositoryInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Password reset by email (S1-03, S1-04, SB-07). The user is read before any company is known, so
 * through User::forSignIn(), and written by their own id. Tokens are Laravel's: 64 characters, one
 * row of password_reset_tokens per email holding its hash, valid 60 minutes (config/auth.php).
 */
final class PasswordResetService
{
    /** The cache key, before the email, of the time its password last changed. */
    private const CHANGED = 'password-changed|';

    /** The hash a token is checked against when the email has no link, so every reset checks one hash. */
    private static ?string $unknown = null;

    public function __construct(private readonly SessionTerminator $sessions, private readonly AuditLogger $audit) {}

    /**
     * Queues the lookup, the token and the email, so neither the answer nor its time says whether
     * the email belongs to a user.
     */
    public function send(string $email): void
    {
        SendPasswordResetLink::dispatch(Str::lower($email));
    }

    /**
     * Run by SendPasswordResetLink: a known active user gets a new token, which replaces an earlier one,
     * and the email. Not when the link was asked for ($askedAt, in milliseconds) before the password last
     * changed (forget), nor longer ago than a link lives, when that mark may have expired.
     */
    public function deliver(string $email, int $askedAt): void
    {
        $email = Str::lower($email);
        // Under the user's row lock, so two jobs for one email write the token row one after the other,
        // and a password change, which writes its mark under that lock, is either seen here or comes after.
        DB::transaction(function () use ($email, $askedAt): void {
            $user = User::forSignIn()->where('email', $email)->where('is_active', true)->lockForUpdate()->first();
            $changedAt = Cache::get(self::CHANGED.$email); // Redis hands the number back as a string
            if ($askedAt <= (is_numeric($changedAt) ? (int) $changedAt : 0) || $askedAt <= now()->subMinutes(self::expire())->getTimestampMs()) {
                return;
            }
            if ($user !== null) {
                $user->notify(new ResetPassword($this->tokens()->create($user)));
            }
        });
    }

    /**
     * Sets the password with a token less than 60 minutes old, once, under the user's row lock so one
     * token sent twice at the same moment passes once; then ends every session (and remember-me) and
     * clears the lockout. A wrong, used or expired token, an unknown email or a switched-off user is
     * validation_failed on token (screens S1, point 4). Its SB-11 audit row is written in the same transaction.
     */
    public function reset(#[SensitiveParameter] string $token, string $email, #[SensitiveParameter] string $password): void
    {
        $email = Str::lower($email);
        $done = DB::transaction(function () use ($token, $email, $password): bool {
            $user = User::forSignIn()->where('email', $email)->lockForUpdate()->first();
            $row = DB::table('password_reset_tokens')->where('email', $email)->first();
            // Exactly one hash check whatever is missing (user, row, or the right token), so the time of a
            // refusal does not say whether the email has an account or a pending link.
            $matches = Hash::check($token, is_string($row?->token) ? $row->token : self::$unknown ??= Hash::make(Str::random(40)));
            $fresh = $row !== null && Carbon::parse($row->created_at)->addMinutes(self::expire())->isFuture();
            if ($user === null || ! $user->is_active || ! $matches || ! $fresh) {
                return false;
            }

            User::forSignIn()->whereKey($user->id)->update(['password' => Hash::make($password), 'failed_login_count' => 0, 'locked_until' => null]);
            $this->forget($user);
            $this->sessions->endAll($user);
            $this->audit->securityEvent('updated', $user, ['action' => 'password_reset']);

            return true;
        });
        if (! $done) {
            throw new ApiException('validation_failed', 422, ['token' => [__('passwords.token', [], 'ar')]]);
        }
    }

    /**
     * Ends a link waiting for $user, and one asked for until now whose job has not run yet: a password
     * changed leaves no working link behind (SB-07). The mark lives as long as a link, the age past
     * which deliver() writes none anyway.
     */
    public function forget(User $user): void
    {
        $this->tokens()->delete($user);
        Cache::put(self::CHANGED.Str::lower($user->email), now()->getTimestampMs(), now()->addMinutes(self::expire()));
    }

    /** How long a link lives, in minutes (config/auth.php). */
    private static function expire(): int
    {
        return (int) config('auth.passwords.users.expire');
    }

    private function tokens(): TokenRepositoryInterface
    {
        $broker = Password::broker();
        assert($broker instanceof PasswordBroker);

        return $broker->getRepository();
    }
}

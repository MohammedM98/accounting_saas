<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Jobs\SendPasswordResetLink;
use App\Modules\Core\Models\User;
use App\Modules\Core\Notifications\ResetPassword;
use App\Support\Exceptions\ApiException;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Auth\Passwords\TokenRepositoryInterface;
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
    public function __construct(private readonly SessionTerminator $sessions) {}

    /**
     * Queues the lookup, the token and the email, so neither the answer nor its time says whether
     * the email belongs to a user.
     */
    public function send(string $email): void
    {
        SendPasswordResetLink::dispatch(Str::lower($email));
    }

    /** Run by SendPasswordResetLink: a known active user gets a new token, which replaces an earlier one, and the email. */
    public function deliver(string $email): void
    {
        $user = User::forSignIn()->where('email', Str::lower($email))->where('is_active', true)->first();
        if ($user !== null) {
            $user->notify(new ResetPassword($this->tokens()->create($user)));
        }
    }

    /**
     * Sets the password with a token less than 60 minutes old, once, under the user's row lock so one
     * token sent twice at the same moment passes once; then ends every session (and remember-me) and
     * clears the lockout. A wrong, used or expired token, an unknown email or a switched-off user is
     * validation_failed on token (screens S1, point 4).
     */
    public function reset(#[SensitiveParameter] string $token, string $email, #[SensitiveParameter] string $password): void
    {
        DB::transaction(function () use ($token, $email, $password): void {
            $user = User::forSignIn()->where('email', Str::lower($email))->lockForUpdate()->first();
            if ($user === null || ! $user->is_active || ! $this->tokens()->exists($user, $token)) {
                throw new ApiException('validation_failed', 422, ['token' => [__('passwords.token', [], 'ar')]]);
            }

            User::forSignIn()->whereKey($user->id)->update(['password' => Hash::make($password), 'failed_login_count' => 0, 'locked_until' => null]);
            $this->tokens()->delete($user);
            $this->sessions->endAll($user);
        });
    }

    private function tokens(): TokenRepositoryInterface
    {
        $broker = Password::broker();
        assert($broker instanceof PasswordBroker);

        return $broker->getRepository();
    }
}

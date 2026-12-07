<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Models\User;
use App\Modules\Core\Notifications\VerifyEmail;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * The email link of S1-02 and S1-06. The link is public, so its user is read before any company is
 * known, through User::forSignIn(), and email_verified_at is written by that user's own id, in one
 * transaction under the row's lock with its audit row (conventions C3, R-11). A
 * verified email changes nothing in what the user may do (screens S1, point 7).
 */
final class EmailVerificationService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * The signature is checked first by the controller; here the hash must be the SHA-1 of the user's
     * current email, so a link sent to an earlier email no longer verifies. Answers false, writing
     * nothing, for an id that is no user or another email's hash (decision 46). A second click keeps
     * the first time.
     */
    public function verify(int $id, string $hash): bool
    {
        return DB::transaction(function () use ($id, $hash) {
            $user = User::forSignIn()->lockForUpdate()->find($id);
            if ($user === null || ! hash_equals(sha1($user->email), $hash)) {
                return false;
            }

            if ($user->email_verified_at === null) {
                $at = now();
                User::forSignIn()->whereKey($user->id)->update(['email_verified_at' => $at]);
                $this->audit->log('updated', $user, ['email_verified_at' => null], ['email_verified_at' => $at]);
            }

            return true;
        });
    }

    /** Queues the email again; an email already verified gets none. */
    public function resend(User $user): void
    {
        if ($user->email_verified_at === null) {
            $user->notify(new VerifyEmail);
        }
    }
}

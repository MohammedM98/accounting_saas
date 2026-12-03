<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Models\User;
use App\Modules\Core\Notifications\VerifyEmail;
use App\Support\Exceptions\ApiException;
use Illuminate\Support\Facades\DB;

/**
 * The email link of S1-02 and S1-06. The link is public, so its user is read before any company is
 * known, through User::forSignIn(), and email_verified_at is written by that user's own id, in one
 * transaction under the row's lock (conventions C3; the audit row joins it in PK-03). A
 * verified email changes nothing in what the user may do (screens S1, point 7).
 */
final class EmailVerificationService
{
    /**
     * The signature is checked by the route (signed); here the hash must be the SHA-1 of the user's
     * current email, so a link sent to an earlier email no longer verifies. A second click keeps
     * the first time.
     */
    public function verify(int $id, string $hash): void
    {
        DB::transaction(function () use ($id, $hash) {
            $user = User::forSignIn()->lockForUpdate()->find($id);
            if ($user === null || ! hash_equals(sha1($user->email), $hash)) {
                throw new ApiException('forbidden', 403);
            }

            User::forSignIn()->whereKey($user->id)->whereNull('email_verified_at')->update(['email_verified_at' => now()]);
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

<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Models\User;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * The signed-in user's own account (S1-07): the profile and the password. The row is written by the
 * user's own id through User::forSignIn(), so it works for the platform owner, who has no company
 * (docs/packages/PK-02.md section 1). The email is not changed here (screens S1, point 8).
 */
final class AccountService
{
    public function __construct(private readonly SessionTerminator $sessions, private readonly AuditLogger $audit, private readonly PasswordResetService $resets) {}

    /** @param  array{name: string, phone?: ?string}  $data */
    public function updateProfile(User $user, array $data): User
    {
        // A phone left out of the body keeps the stored one; a null phone clears it.
        $values = array_intersect_key($data, ['name' => true, 'phone' => true]);
        DB::transaction(function () use ($user, $values): void {
            // Compared with the stored row under its lock, so two saves at once each log what they replaced.
            $row = User::forSignIn()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            User::forSignIn()->whereKey($user->id)->update($values);
            // Written through a query, so no model event: the row of what changed is written here (R-11).
            $changed = array_filter($values, fn ($value, $key) => $value !== $row->getAttribute($key), ARRAY_FILTER_USE_BOTH);
            if ($changed !== []) {
                $this->audit->log('updated', $row, $row->only(array_keys($changed)), $changed);
            }
        });

        return $user->forceFill($values);
    }

    /**
     * The new password, then every other session of the user ends (SB-07); this browser keeps its
     * session, and when remembered a cookie of the new remember token. The current password was
     * checked by the request (decision 54).
     */
    public function changePassword(User $user, #[SensitiveParameter] string $password): void
    {
        DB::transaction(function () use ($user, $password): void {
            $user->forceFill(['password' => $password]); // hashed by the model's cast
            User::forSignIn()->whereKey($user->id)->update(['password' => $user->getAuthPassword()]);
            $this->audit->securityEvent('updated', $user, ['action' => 'password_changed']);
            $this->resets->forget($user); // a link sent before no longer works

            $current = SessionTerminator::currentId();
            $current !== null ? $this->sessions->endOthers($user, $current) : $this->sessions->endAll($user);
        });
    }
}

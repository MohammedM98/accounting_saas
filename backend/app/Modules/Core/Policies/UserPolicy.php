<?php

namespace App\Modules\Core\Policies;

use App\Modules\Core\Models\User;

/** The users of S1-08 and S1-09 are the owner's (users.manage); audit.view reads their names for the user filter of S1-13. */
final class UserPolicy extends Policy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'users.manage') || $this->allows($user, 'audit.view');
    }

    /** Every other action: show, add, edit, switch off and on, reset two-factor. */
    public function manage(User $user, ?User $target = null): bool
    {
        return $this->allows($user, 'users.manage');
    }
}

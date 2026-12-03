<?php

namespace App\Modules\Core\Policies;

use App\Modules\Core\Models\User;

/** The roles are read-only (plan section A9): S1-10 reads them, and S1-08 and S1-09 for the role select. */
final class RolePolicy extends Policy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'roles.view') || $this->allows($user, 'users.manage');
    }
}

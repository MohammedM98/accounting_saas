<?php

namespace App\Modules\Core\Policies;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\User;

/**
 * The branches of S1-11 are written by the owner (branches.manage). Every user of the company reads
 * the list, for the branch switch of S1-06 and the branch field of documents: any role holding any
 * ability of C5 (every role does), never the platform owner, who has no company and no ability
 * (docs/packages/PK-03.md section 1).
 */
final class BranchPolicy extends Policy
{
    public function viewAny(User $user): bool
    {
        return $user->tenant_id !== null && $user->abilities() !== [];
    }

    /** Every write: add, edit, make the default, switch off and on, delete. */
    public function manage(User $user, ?Branch $branch = null): bool
    {
        return $this->allows($user, 'branches.manage');
    }
}

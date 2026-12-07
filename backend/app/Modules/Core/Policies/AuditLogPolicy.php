<?php

namespace App\Modules\Core\Policies;

use App\Modules\Core\Models\User;

/** The audit log of S1-13 is read with audit.view (the owner and the accountant); nothing writes it from outside (R-11). */
final class AuditLogPolicy extends Policy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'audit.view');
    }
}

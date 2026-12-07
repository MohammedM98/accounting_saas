<?php

namespace App\Modules\Core\Policies;

use App\Modules\Core\Models\User;

/** The company settings of S1-12 are the owner's (settings.manage); every user reads the header from GET /api/v1/me (decision 45). */
final class SettingsPolicy extends Policy
{
    public function manage(User $user): bool
    {
        return $this->allows($user, 'settings.manage');
    }
}

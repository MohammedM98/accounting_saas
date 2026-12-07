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

    /**
     * The logo is read by every user of the company whose role holds any ability of C5 (every role
     * does), never by the platform owner, who has no company and no ability (screens S1, point 19).
     */
    public function viewLogo(User $user): bool
    {
        return $user->tenant_id !== null && $user->abilities() !== [];
    }
}

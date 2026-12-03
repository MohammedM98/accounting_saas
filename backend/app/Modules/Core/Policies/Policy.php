<?php

namespace App\Modules\Core\Policies;

use App\Modules\Core\Models\User;

/**
 * The base of every policy (SB-02): a check asks for an ability of conventions C5, never a role
 * name; tests/Arch/PolicyTest.php refuses a policy that names one. The platform owner holds no
 * company ability, so every check refuses them.
 */
abstract class Policy
{
    protected function allows(User $user, string $ability): bool
    {
        return $user->hasAbility($ability);
    }
}

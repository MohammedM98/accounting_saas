<?php

namespace App\Modules\Platform\Policies;

use App\Modules\Core\Models\User;
use App\Modules\Core\Policies\Policy;

/** The company's subscription page and its renewal request (S5-01) are the owner's: subscription.manage. */
final class SubscriptionPolicy extends Policy
{
    public function manage(User $user): bool
    {
        return $this->allows($user, 'subscription.manage');
    }
}

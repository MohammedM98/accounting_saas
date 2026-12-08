<?php

namespace App\Modules\Accounting\Policies;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Core\Models\User;
use App\Modules\Core\Policies\Policy;

/**
 * The currencies of S2-03 are read by every user of the company, because every document form picks
 * one (screens S2, S2-03 API part): any role holding any ability of C5 (every role does), never the
 * platform owner, who has no company and no ability. Every write needs currencies.manage.
 */
final class CurrencyPolicy extends Policy
{
    public function viewAny(User $user): bool
    {
        return $user->tenant_id !== null && $user->abilities() !== [];
    }

    /** Every write: add, edit, switch off and on. */
    public function manage(User $user, ?Currency $currency = null): bool
    {
        return $this->allows($user, 'currencies.manage');
    }
}

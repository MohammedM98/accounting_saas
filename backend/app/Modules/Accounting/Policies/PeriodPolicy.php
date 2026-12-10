<?php

namespace App\Modules\Accounting\Policies;

use App\Modules\Accounting\Models\Period;
use App\Modules\Core\Models\User;
use App\Modules\Core\Policies\Policy;

/**
 * The periods of S2-04: listed on periods.manage (the years' pane), and on reports.view read only, for
 * the quick choice «هذه الفترة» of S2-09 and S4's reports (PK-05-P3-10); locked and unlocked on
 * periods.lock (screens S2, point 8).
 */
final class PeriodPolicy extends Policy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'periods.manage') || $this->allows($user, 'reports.view');
    }

    /** Lock and unlock. */
    public function lock(User $user, Period $period): bool
    {
        return $this->allows($user, 'periods.lock');
    }
}

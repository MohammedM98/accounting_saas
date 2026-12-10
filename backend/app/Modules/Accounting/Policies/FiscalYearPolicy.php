<?php

namespace App\Modules\Accounting\Policies;

use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Core\Models\User;
use App\Modules\Core\Policies\Policy;

/**
 * The fiscal years of S2-04 are listed by every user of the company: the year switch of the shell and
 * the year selects of the reports read them (screens S2, S2-04 API part); any role holding any
 * ability of C5, never the platform owner. Creating and deleting a year needs periods.manage; its close
 * preview and its close need periods.lock (screens S2, point 8).
 */
final class FiscalYearPolicy extends Policy
{
    public function viewAny(User $user): bool
    {
        return $user->tenant_id !== null && $user->abilities() !== [];
    }

    /** Create and delete. */
    public function manage(User $user, ?FiscalYear $year = null): bool
    {
        return $this->allows($user, 'periods.manage');
    }

    /** The close preview and the close (V-07). */
    public function close(User $user, FiscalYear $year): bool
    {
        return $this->allows($user, 'periods.lock');
    }
}

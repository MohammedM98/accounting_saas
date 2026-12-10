<?php

namespace App\Modules\Accounting\Policies;

use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Core\Models\User;
use App\Modules\Core\Policies\Policy;

/**
 * The cost centers of S2-08 are kept with cost-centers.manage. The list and one center are also read
 * by the pickers and report filters of the screens that create documents or read reports (screens
 * S2, point 1); every write needs cost-centers.manage.
 */
final class CostCenterPolicy extends Policy
{
    /** The abilities, besides cost-centers.manage, of the screens whose pickers and filters read cost centers. */
    public const PICKERS = ['journal.create', 'invoices.create', 'vouchers.create', 'reports.view'];

    public function viewAny(User $user): bool
    {
        foreach (['cost-centers.manage', ...self::PICKERS] as $ability) {
            if ($this->allows($user, $ability)) {
                return true;
            }
        }

        return false;
    }

    public function view(User $user, CostCenter $center): bool
    {
        return $this->viewAny($user);
    }

    public function manage(User $user, ?CostCenter $center = null): bool
    {
        return $this->allows($user, 'cost-centers.manage');
    }
}

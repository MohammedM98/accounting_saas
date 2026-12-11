<?php

namespace App\Modules\Accounting\Policies;

use App\Modules\Accounting\Models\Tax;
use App\Modules\Core\Models\User;
use App\Modules\Core\Policies\Policy;

/**
 * The taxes of S3-03 are kept with taxes.manage. The list is also read by the pickers of the invoice
 * lines, the defaults of S1-12 and the tax report's filter (screens S3, point 1); every write needs
 * taxes.manage.
 */
final class TaxPolicy extends Policy
{
    /** The abilities, besides taxes.manage, of the screens whose pickers and filters read taxes. */
    public const PICKERS = ['invoices.create', 'settings.manage', 'reports.view'];

    public function viewAny(User $user): bool
    {
        foreach (['taxes.manage', ...self::PICKERS] as $ability) {
            if ($this->allows($user, $ability)) {
                return true;
            }
        }

        return false;
    }

    public function manage(User $user, ?Tax $tax = null): bool
    {
        return $this->allows($user, 'taxes.manage');
    }
}

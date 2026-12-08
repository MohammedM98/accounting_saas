<?php

namespace App\Modules\Accounting\Policies;

use App\Modules\Accounting\Models\Account;
use App\Modules\Core\Models\User;
use App\Modules\Core\Policies\Policy;

/**
 * The chart of S2-01 is read with accounts.view, and its list also by the account pickers of other
 * screens, without balances (screens S2, point 1). One account is read with accounts.view only.
 */
final class AccountPolicy extends Policy
{
    /** The abilities of the screens whose pickers list accounts. */
    public const PICKERS = ['journal.create', 'invoices.create', 'vouchers.create', 'partners.manage', 'taxes.manage',
        'cash-accounts.manage', 'reports.view'];

    public function viewAny(User $user): bool
    {
        foreach (['accounts.view', ...self::PICKERS] as $ability) {
            if ($this->allows($user, $ability)) {
                return true;
            }
        }

        return false;
    }

    public function view(User $user, Account $account): bool
    {
        return $this->allows($user, 'accounts.view');
    }
}

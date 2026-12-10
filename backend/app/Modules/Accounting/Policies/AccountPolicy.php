<?php

namespace App\Modules\Accounting\Policies;

use App\Modules\Accounting\Models\Account;
use App\Modules\Core\Models\User;
use App\Modules\Core\Policies\Policy;

/**
 * The chart of S2-01 is read with accounts.view, and its list also by the account pickers of other
 * screens, without balances (screens S2, point 1); its balances need accounts.view. One account and the export are read with accounts.view only; every
 * write (add, edit, switch off and on, delete) needs accounts.manage.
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

    /** The balances of the list (include=balance): accounts.view only; the pickers' abilities get the list without them. */
    public function viewBalances(User $user): bool
    {
        return $this->allows($user, 'accounts.view');
    }

    /** The export of S2-01: the whole chart as a file, on accounts.view (screens S2, point 1: not for the pickers). */
    public function export(User $user): bool
    {
        return $this->allows($user, 'accounts.view');
    }

    public function manage(User $user, ?Account $account = null): bool
    {
        return $this->allows($user, 'accounts.manage');
    }
}

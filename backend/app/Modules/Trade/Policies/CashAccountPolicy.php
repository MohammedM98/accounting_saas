<?php

namespace App\Modules\Trade\Policies;

use App\Modules\Core\Models\User;
use App\Modules\Core\Policies\Policy;
use App\Modules\Trade\Models\CashAccount;

/**
 * The cash boxes and banks of S3-04: listed on cash-accounts.manage and by the voucher and cheque
 * pickers and filters (vouchers.create, cheques.manage, vouchers.view, cheques.view; screens S3-04
 * part 5), whose users get no balance; the balances and every write on cash-accounts.manage.
 */
final class CashAccountPolicy extends Policy
{
    private const LIST = ['cash-accounts.manage', 'vouchers.create', 'cheques.manage', 'vouchers.view', 'cheques.view'];

    public function viewAny(User $user): bool
    {
        foreach (self::LIST as $ability) {
            if ($this->allows($user, $ability)) {
                return true;
            }
        }

        return false;
    }

    public function viewBalance(User $user): bool
    {
        return $this->allows($user, 'cash-accounts.manage');
    }

    public function manage(User $user, ?CashAccount $cashAccount = null): bool
    {
        return $this->allows($user, 'cash-accounts.manage');
    }
}

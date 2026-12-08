<?php

namespace App\Modules\Accounting\Policies;

use App\Modules\Accounting\Models\ExchangeRate;
use App\Modules\Core\Models\User;
use App\Modules\Core\Policies\Policy;

/**
 * The exchange rates of S2-03 are listed and written on currencies.manage; the latest rate of a date
 * is also read by the document forms (journal.create, invoices.create, vouchers.create), never by a
 * viewer (docs/packages/PK-04.md section 1).
 */
final class ExchangeRatePolicy extends Policy
{
    /** The forms that ask for the latest rate of their date. */
    public const DOCUMENTS = ['journal.create', 'invoices.create', 'vouchers.create'];

    /** Every route but latest: list, add, edit, delete. */
    public function manage(User $user, ?ExchangeRate $rate = null): bool
    {
        return $this->allows($user, 'currencies.manage');
    }

    public function latest(User $user): bool
    {
        foreach (['currencies.manage', ...self::DOCUMENTS] as $ability) {
            if ($this->allows($user, $ability)) {
                return true;
            }
        }

        return false;
    }
}

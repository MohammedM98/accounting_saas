<?php

namespace App\Modules\Trade\Enums;

/** cash_accounts.type (database section 5): a cash box or a bank account. */
enum CashAccountType: string
{
    case Cash = 'cash';
    case Bank = 'bank';
}

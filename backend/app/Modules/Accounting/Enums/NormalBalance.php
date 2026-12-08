<?php

namespace App\Modules\Accounting\Enums;

/** accounts.normal_balance (database section 4): the side on which the account's balance grows. */
enum NormalBalance: string
{
    case Debit = 'debit';
    case Credit = 'credit';
}

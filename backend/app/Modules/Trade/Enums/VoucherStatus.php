<?php

namespace App\Modules\Trade\Enums;

/** vouchers.status (database section 5); reversed is undone by a reversing voucher (rules 4.16). */
enum VoucherStatus: string
{
    case Draft = 'draft';
    case Posted = 'posted';
    case Reversed = 'reversed';
}

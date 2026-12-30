<?php

namespace App\Modules\Trade\Enums;

/** vouchers.type (database section 5): money received or paid. */
enum VoucherType: string
{
    case Receipt = 'receipt';
    case Payment = 'payment';
}

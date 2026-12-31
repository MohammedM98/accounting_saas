<?php

namespace App\Modules\Trade\Enums;

/** vouchers.payment_method (database section 5): through a cash box, through a bank, or by cheques (V-30). */
enum PaymentMethod: string
{
    case Cash = 'cash';
    case BankTransfer = 'bank_transfer';
    case Cheque = 'cheque';
}

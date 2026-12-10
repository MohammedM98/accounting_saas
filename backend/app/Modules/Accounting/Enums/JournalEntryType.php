<?php

namespace App\Modules\Accounting\Enums;

/** journal_entries.type (database section 4): what made the entry. */
enum JournalEntryType: string
{
    case Manual = 'manual';
    case Opening = 'opening';
    case SalesInvoice = 'sales_invoice';
    case PurchaseInvoice = 'purchase_invoice';
    case SalesReturn = 'sales_return';
    case PurchaseReturn = 'purchase_return';
    case Receipt = 'receipt';
    case Payment = 'payment';
    case Cheque = 'cheque';
    case Closing = 'closing';
    case Reversal = 'reversal';
}

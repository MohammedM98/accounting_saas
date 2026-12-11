<?php

namespace App\Modules\Trade\Enums;

/** invoices.type (database section 5): a sales or purchase invoice, or a return of one. */
enum InvoiceType: string
{
    case Sales = 'sales';
    case Purchase = 'purchase';
    case SalesReturn = 'sales_return';
    case PurchaseReturn = 'purchase_return';
}

<?php

namespace App\Modules\Trade\Enums;

/** invoices.status (database section 5, rules 4.15); cancelled is fully returned. */
enum InvoiceStatus: string
{
    case Draft = 'draft';
    case Approved = 'approved';
    case PartiallyPaid = 'partially_paid';
    case Paid = 'paid';
    case Cancelled = 'cancelled';
}

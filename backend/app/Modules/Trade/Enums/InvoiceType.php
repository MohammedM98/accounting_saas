<?php

namespace App\Modules\Trade\Enums;

/** invoices.type (database section 5): a sales or purchase invoice, or a return of one. */
enum InvoiceType: string
{
    case Sales = 'sales';
    case Purchase = 'purchase';
    case SalesReturn = 'sales_return';
    case PurchaseReturn = 'purchase_return';

    public function isReturn(): bool
    {
        return $this === self::SalesReturn || $this === self::PurchaseReturn;
    }

    /** The customer's side: a sales invoice or its return. */
    public function isSales(): bool
    {
        return $this === self::Sales || $this === self::SalesReturn;
    }

    /** Its number series (document_sequences.document_type). */
    public function series(): string
    {
        return $this->isReturn() ? $this->value : "{$this->value}_invoice";
    }
}

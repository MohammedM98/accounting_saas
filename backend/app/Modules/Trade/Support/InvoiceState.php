<?php

namespace App\Modules\Trade\Support;

use App\Modules\Trade\Enums\InvoiceStatus;
use App\Modules\Trade\Models\Invoice;
use App\Support\Money;

/**
 * The state of a booked invoice, calculated and never typed (rules 4.15). The caller holds the invoice's row lock, in
 * the transaction of the entry that moved the numbers (R-04): the approval of a return here, vouchers and cheques in PK-08.
 */
final class InvoiceState
{
    /** $return, just approved, gives back its total of $original. */
    public static function returned(Invoice $original, Invoice $return): void
    {
        $original->forceFill(['returned_total' => Money::add($original->returned_total, $return->total)]);
        self::recalculate($original);
    }

    /** The table of rules 4.15, in its order; saves the invoice. */
    public static function recalculate(Invoice $invoice): void
    {
        $invoice->forceFill(['status' => match (true) {
            Money::compare($invoice->returned_total, $invoice->total) >= 0 => InvoiceStatus::Cancelled,
            Money::compare(Money::add($invoice->paid_amount, $invoice->returned_total), $invoice->total) >= 0 => InvoiceStatus::Paid,
            Money::compare($invoice->paid_amount, '0') > 0 => InvoiceStatus::PartiallyPaid,
            default => InvoiceStatus::Approved,
        }])->save();
    }
}

<?php

namespace App\Modules\Trade\Policies;

use App\Modules\Core\Models\User;
use App\Modules\Core\Policies\Policy;
use App\Modules\Trade\Enums\InvoiceStatus;
use App\Modules\Trade\Enums\InvoiceType;
use App\Modules\Trade\Models\Invoice;
use App\Support\Money;

/**
 * The invoices and returns of S3-05 to S3-11 (docs/packages/PK-07.md section 1): read on invoices.view;
 * drafts written, previewed and deleted on invoices.create by any holder, whoever wrote them. update and
 * delete are for drafts only (V-24); the routes answer a holder of invoices.create 409 document_not_draft on
 * any other invoice (SaveInvoiceRequest, InvoiceService's lock), not this 403. Every method answers yes or no,
 * so a resource may ask it for its `can`. approve, return and settle with an invoice give that `can`.
 */
final class InvoicePolicy extends Policy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'invoices.view');
    }

    public function view(User $user, Invoice $invoice): bool
    {
        return $this->allows($user, 'invoices.view');
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'invoices.create');
    }

    public function update(User $user, Invoice $invoice): bool
    {
        return $this->create($user) && $invoice->status === InvoiceStatus::Draft;
    }

    public function delete(User $user, Invoice $invoice): bool
    {
        return $this->update($user, $invoice);
    }

    public function approve(User $user, ?Invoice $invoice = null): bool
    {
        return $this->allows($user, 'invoices.approve') && ($invoice === null || $invoice->status === InvoiceStatus::Draft);
    }

    /**
     * A return of a booked sales or purchase invoice, not cancelled, with a quantity left on some line
     * (decision 104); $returnable is the quantity left per line, as InvoiceResource reads it.
     *
     * @param  array<int, string>  $returnable
     */
    public function return(User $user, Invoice $invoice, array $returnable = []): bool
    {
        return $this->create($user) && self::booked($invoice)
            && array_filter($returnable, fn (string $left) => Money::compare($left, '0') > 0) !== [];
    }

    /** A receipt or payment voucher for a booked sales or purchase invoice not yet paid, with an open balance above zero (S3-09; PK-08 opens it). */
    public function settle(User $user, Invoice $invoice): bool
    {
        return $this->allows($user, 'vouchers.create') && self::booked($invoice) && $invoice->status !== InvoiceStatus::Paid
            && Money::compare((string) $invoice->openBalance(), '0') > 0;
    }

    /** A sales or purchase invoice that is approved, partly paid or paid. */
    private static function booked(Invoice $invoice): bool
    {
        return in_array($invoice->type, [InvoiceType::Sales, InvoiceType::Purchase], true)
            && in_array($invoice->status, [InvoiceStatus::Approved, InvoiceStatus::PartiallyPaid, InvoiceStatus::Paid], true);
    }
}

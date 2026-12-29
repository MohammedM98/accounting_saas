<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\InvoiceResource;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Services\InvoiceService;

/** Approves a draft invoice on invoices.approve (S3-06, S3-08): its number and its entry at once, through InvoiceService only; answers it as GET does. */
final class InvoiceApproveController extends Controller
{
    public function approve(Invoice $invoice, InvoiceService $invoices): InvoiceResource
    {
        // The ability only: InvoiceService::approve answers any invoice but a draft 409 document_not_draft under its row lock (V-24).
        $this->authorize('approve', Invoice::class);

        return InvoiceController::answer($invoices->approve($invoice));
    }
}

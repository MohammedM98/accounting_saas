<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Trade\Http\Requests\PreviewInvoiceRequest;
use App\Modules\Trade\Http\Resources\InvoicePreviewResource;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Services\InvoiceService;

/**
 * The amounts S3-06 and S3-08 show as the user types (POST /api/v1/invoices/preview, invoices.create):
 * InvoiceService::preview on the lines it can read, with the proposed due date, the period and the credit
 * warning of InvoicePreviewResource. Writes nothing.
 */
final class InvoicePreviewController extends Controller
{
    public function preview(PreviewInvoiceRequest $request, InvoiceService $invoices): InvoicePreviewResource
    {
        $this->authorize('create', Invoice::class);
        $currency = $request->currency();
        $items = $request->readableItems($currency);
        $totals = $invoices->preview(['currency' => $currency, 'exchange_rate' => $request->rate(),
            'prices_include_tax' => $request->pricesIncludeTax(), 'items' => array_values($items)]);

        return new InvoicePreviewResource($totals, array_map(fn (array $item) => $item['tax_rate'], $items), $request->partner(), $request->isSales(),
            $request->invoiceDate(), $request->period());
    }
}

<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Trade\Enums\InvoiceType;
use App\Modules\Trade\Http\Requests\PreviewInvoiceRequest;
use App\Modules\Trade\Http\Resources\InvoicePreviewResource;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Services\InvoiceService;
use App\Modules\Trade\Services\ReturnLines;

/**
 * The amounts S3-06, S3-08 and S3-11 show as the user types (POST /api/v1/invoices/preview, invoices.create):
 * InvoiceService::preview on the lines it can read, with the proposed due date, the period and the credit
 * warning of InvoicePreviewResource. Writes nothing.
 */
final class InvoicePreviewController extends Controller
{
    public function preview(PreviewInvoiceRequest $request, InvoiceService $invoices, ReturnLines $returns): InvoicePreviewResource
    {
        $this->authorize('create', Invoice::class);
        $type = $request->type();
        if ($type?->isReturn()) {
            $original = $request->original($type);
            $items = $original === null ? [] : $returns->readable($original, $request->lines());
            $totals = $invoices->preview(['currency' => $original?->currency, 'exchange_rate' => $original->exchange_rate ?? Currency::BASE_RATE,
                'prices_include_tax' => false, 'items' => [], 'copies' => array_values($items)]);
        } else {
            $currency = $request->currency();
            $items = $request->readableItems($currency);
            $totals = $invoices->preview(['currency' => $currency, 'exchange_rate' => $request->rate(),
                'prices_include_tax' => $request->pricesIncludeTax(), 'items' => array_values($items)]);
        }

        return new InvoicePreviewResource($totals, array_map(fn (array $item) => $item['tax_rate'], $items), $type?->isReturn() ? null : $request->partner(),
            $type === InvoiceType::Sales, $request->invoiceDate(), $request->period());
    }
}

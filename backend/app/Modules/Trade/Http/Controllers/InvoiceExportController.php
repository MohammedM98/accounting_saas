<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Trade\Http\Requests\ExportInvoiceRequest;
use App\Modules\Trade\Http\Requests\ExportInvoicesRequest;
use App\Modules\Trade\Http\Requests\PrintInvoicesRequest;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Queries\InvoiceList;
use App\Modules\Trade\Services\InvoicePrint;
use App\Support\Export\Exporter;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The files of the invoices and returns on invoices.view, through Exporter (PK-07-P3-05): the filtered list of S3-05, S3-07
 * or S3-10 as Excel (at most 10,000 rows), one invoice in S3-09's print layout as a PDF, and the ticked ones in one PDF.
 */
final class InvoiceExportController extends Controller
{
    public function invoices(ExportInvoicesRequest $request, InvoiceList $list, Exporter $exporter): StreamedResponse
    {
        $this->authorize('viewAny', Invoice::class);
        $filters = $request->filters();

        /** @var array<string, string> $headers */
        $headers = __("export.invoices.headers.{$filters['type']}");

        return $exporter->xlsx((string) __("export.invoices.titles.{$filters['type']}"), array_values($headers), $list->export($filters));
    }

    public function ticked(PrintInvoicesRequest $request, InvoicePrint $print): Response
    {
        $this->authorize('viewAny', Invoice::class);

        return $print->many($request->ids());
    }

    public function invoice(ExportInvoiceRequest $request, Invoice $invoice, InvoicePrint $print): Response
    {
        $this->authorize('view', $invoice);

        return $print->one($invoice);
    }
}

<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Trade\Http\Requests\ListInvoicesRequest;
use App\Modules\Trade\Http\Requests\SaveInvoiceRequest;
use App\Modules\Trade\Http\Resources\InvoiceDeletedResource;
use App\Modules\Trade\Http\Resources\InvoiceListResource;
use App\Modules\Trade\Http\Resources\InvoiceResource;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Queries\InvoiceList;
use App\Modules\Trade\Services\InvoiceService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The invoices and returns of S3-05 to S3-11: the list of one type with its strip and one invoice read on invoices.view; a draft saved,
 * replaced and deleted on invoices.create, through InvoiceService only. Another company's invoice is a 404
 * (route binding in the company); one that is no draft answers 409 document_not_draft to PUT and DELETE (V-24).
 */
final class InvoiceController extends Controller
{
    public function index(ListInvoicesRequest $request, InvoiceList $list): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Invoice::class);
        $filters = $request->filters();
        $page = $list->page($filters);

        return InvoiceListResource::collection($page->items())->additional(['meta' => ['page' => $page->currentPage(),
            'per_page' => $page->perPage(), 'total' => $page->total(), ...$list->stats($filters)]]);
    }

    public function show(Invoice $invoice): InvoiceResource
    {
        $this->authorize('view', $invoice);

        return self::answer($invoice);
    }

    public function store(SaveInvoiceRequest $request, InvoiceService $invoices): InvoiceResource
    {
        $this->authorize('create', Invoice::class);

        return self::answer($invoices->saveDraft($request->type(), $request->head(), $request->items()));
    }

    public function update(SaveInvoiceRequest $request, Invoice $invoice, InvoiceService $invoices): InvoiceResource
    {
        $this->authorize('update', $invoice);

        return self::answer($invoices->saveDraft($request->type(), $request->head(), $request->items(), $invoice));
    }

    public function destroy(Invoice $invoice, InvoiceService $invoices): InvoiceDeletedResource
    {
        // The ability only: InvoiceService::deleteDraft answers any invoice but a draft 409 document_not_draft under its row lock (V-24).
        $this->authorize('create', Invoice::class);
        $invoices->deleteDraft($invoice);

        return new InvoiceDeletedResource(null);
    }

    /** The invoice as GET /api/v1/invoices/{id} answers it (201 when it was just created). */
    public static function answer(Invoice $invoice): InvoiceResource
    {
        return new InvoiceResource($invoice->load(['branch', 'partner', 'currency', 'originalInvoice', 'journalEntry', 'creator', 'approver',
            'items.account', 'items.costCenter', 'items.tax', 'returns']));
    }
}

<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Requests\GeneralLedgerRequest;
use App\Modules\Accounting\Http\Resources\LedgerLineResource;
use App\Modules\Accounting\Queries\GeneralLedgerQuery;
use App\Modules\Accounting\Queries\LedgerPage;
use App\Support\Export\Exporter;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The general ledger of S2-09 on reports.view (ReportPolicy, the 'reports' gate): one page of lines
 * with the account strip's figures in meta, and the file of every line of the range, Excel or the PDF
 * that "طباعة" prints (screens S2, point 10). Every figure is GeneralLedgerQuery's.
 */
final class GeneralLedgerController extends Controller
{
    public function index(GeneralLedgerRequest $request, GeneralLedgerQuery $ledger): AnonymousResourceCollection
    {
        $this->authorize('reports');
        $page = $ledger->run($request->filters());

        return LedgerLineResource::collection(iterator_to_array($page, false))->additional(['meta' => $page->meta]);
    }

    public function export(GeneralLedgerRequest $request, GeneralLedgerQuery $ledger, Exporter $exporter): Response|StreamedResponse
    {
        $this->authorize('reports');
        $filters = $request->filters();
        $title = (string) __('export.general_ledger.title');
        /** @var list<string> $headers */
        $headers = __('export.general_ledger.headers');
        $pdf = $request->fileFormat() === 'pdf';

        return $ledger->export($filters, $pdf ? 'pdf' : 'xlsx', fn (LedgerPage $page) => $pdf
            ? $exporter->pdf('print.general-ledger', ['title' => $title, 'page' => $page, 'filters' => $filters, 'names' => $ledger->names($filters)],
                "{$title} {$page->meta['account']['code']}")
            : $exporter->xlsx("{$title} {$page->meta['account']['code']}", $headers, $ledger->rows($page, $filters)));
    }
}

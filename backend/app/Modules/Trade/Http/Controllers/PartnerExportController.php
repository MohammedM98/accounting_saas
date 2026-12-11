<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Trade\Http\Requests\ExportPartnersRequest;
use App\Modules\Trade\Models\Partner;
use App\Modules\Trade\Queries\PartnerList;
use App\Support\Export\Exporter;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** S3-01's filtered list as Excel with the balances, on partners.view, through Exporter (at most 10,000 rows). */
final class PartnerExportController extends Controller
{
    public function partners(ExportPartnersRequest $request, PartnerList $list, Exporter $exporter): StreamedResponse
    {
        $this->authorize('viewAny', Partner::class);

        /** @var list<string> $headers */
        $headers = __('export.partners.headers');

        return $exporter->xlsx((string) __('export.partners.title'), $headers, $list->export($request->filters()));
    }
}

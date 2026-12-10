<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Platform\Http\Requests\PlatformCompanyDetailRequest;
use App\Modules\Platform\Http\Requests\PlatformCompanyListRequest;
use App\Modules\Platform\Http\Resources\PlatformCompanyDetailResource;
use App\Modules\Platform\Http\Resources\PlatformCompanyResource;
use App\Modules\Platform\Queries\CompanyDetail;
use App\Modules\Platform\Queries\CompanyList;
use App\Support\AuditLogger;
use App\Support\Export\Exporter;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The platform owner's companies (S5-05, S5-06): the list, its Excel file and one company. */
final class PlatformCompanyController extends Controller
{
    public function index(PlatformCompanyListRequest $request, CompanyList $list): AnonymousResourceCollection
    {
        $this->authorize('platform');

        $filters = $request->filters();
        $page = $list->page($filters);

        return PlatformCompanyResource::collection($page['rows'])->additional(['meta' => [
            'page' => $filters['page'], 'per_page' => $filters['per_page'], 'total' => $page['stats']['total'], 'stats' => $page['stats'],
        ]]);
    }

    /** The filtered list as S5-05 shows it, at most 10,000 rows; a platform audit row exported (S5-05 part 5). */
    public function export(PlatformCompanyListRequest $request, CompanyList $list, Exporter $exporter, AuditLogger $audit): StreamedResponse
    {
        $this->authorize('platform');

        $rows = $list->export($request->filters());
        /** @var list<string> $headers */
        $headers = __('export.platform_companies.headers');
        $file = $exporter->xlsx((string) __('export.platform_companies.title'), $headers, $rows);
        // No company and no record: a platform row (tenant_id NULL) by the platform owner.
        $audit->log('exported', null, null, ['export' => 'platform_companies', 'format' => 'xlsx', 'rows' => count($rows)]);

        return $file;
    }

    public function show(PlatformCompanyDetailRequest $request, int $id, CompanyDetail $detail): PlatformCompanyDetailResource
    {
        $this->authorize('platform');

        return new PlatformCompanyDetailResource($detail->run($id, $request->eventsPage()));
    }
}

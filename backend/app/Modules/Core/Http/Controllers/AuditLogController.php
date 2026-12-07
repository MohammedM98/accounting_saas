<?php

namespace App\Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\Requests\ListAuditLogsRequest;
use App\Modules\Core\Http\Resources\AuditLogResource;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Queries\AuditLogQuery;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** The audit log of S1-13, read-only: there is no route that writes, changes or deletes a row (R-11). */
final class AuditLogController extends Controller
{
    public function index(ListAuditLogsRequest $request, AuditLogQuery $logs): AnonymousResourceCollection
    {
        $this->authorize('viewAny', AuditLog::class);

        $page = $logs->list($request->filters());

        return AuditLogResource::collection($page->items())
            ->additional(['meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]]);
    }
}

<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Resources\ClosePreviewResource;
use App\Modules\Accounting\Http\Resources\FiscalYearResource;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Services\YearCloseService;

/**
 * Closing a fiscal year from S2-04 (V-07) on periods.lock: the preview of its checks, then the close.
 * Another company's year is a 404 (route binding in the company).
 */
final class YearCloseController extends Controller
{
    public function preview(FiscalYear $fiscalYear, YearCloseService $close): ClosePreviewResource
    {
        $this->authorize('close', $fiscalYear);

        return new ClosePreviewResource($close->preview($fiscalYear));
    }

    public function close(FiscalYear $fiscalYear, YearCloseService $close): FiscalYearResource
    {
        $this->authorize('close', $fiscalYear);

        return new FiscalYearResource($close->close($fiscalYear));
    }
}

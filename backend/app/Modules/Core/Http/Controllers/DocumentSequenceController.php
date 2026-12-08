<?php

namespace App\Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\Requests\ListDocumentSequencesRequest;
use App\Modules\Core\Http\Resources\DocumentSequenceResource;
use App\Modules\Core\Models\TenantSetting;
use App\Support\DocumentSequences;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** GET /api/v1/document-sequences: the numbering tab of S1-12, read-only (screens S1, point 14); there is no write route. */
final class DocumentSequenceController extends Controller
{
    public function index(ListDocumentSequencesRequest $request, DocumentSequences $sequences): AnonymousResourceCollection
    {
        $this->authorize('manage', TenantSetting::class);

        $series = $request->series() ?? $sequences->currentSeries();

        // No year contains today: the numbering tab's empty state (decision 71).
        return DocumentSequenceResource::collection($series === null ? [] : $sequences->ofSeries($series));
    }
}

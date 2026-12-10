<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Requests\PreviewJournalEntryRequest;
use App\Modules\Accounting\Http\Resources\JournalPreviewResource;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\PostingService;

/**
 * The totals S2-06 shows as the user types (POST /api/v1/journal-entries/preview, journal.create):
 * PostingService::preview on the lines it can read; writes nothing.
 */
final class JournalPreviewController extends Controller
{
    public function preview(PreviewJournalEntryRequest $request, PostingService $posting): JournalPreviewResource
    {
        $this->authorize('create', JournalEntry::class);
        $lines = $request->readableLines();

        return new JournalPreviewResource($posting->preview($lines), array_keys($lines), $request->period());
    }
}

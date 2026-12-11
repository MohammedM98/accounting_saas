<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Requests\ListJournalEntriesRequest;
use App\Modules\Accounting\Http\Requests\SaveJournalEntryRequest;
use App\Modules\Accounting\Http\Resources\JournalEntryDeletedResource;
use App\Modules\Accounting\Http\Resources\JournalEntryListResource;
use App\Modules\Accounting\Http\Resources\JournalEntryResource;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Queries\JournalEntryList;
use App\Modules\Accounting\Services\PostingService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The journal entries of S2-05 to S2-07: the list and one entry read on journal.view; a draft saved, replaced and
 * deleted on journal.create, through PostingService only (R-10). Another company's entry is a 404
 * (route binding in the company); a posted one answers 409 entry_not_draft to PUT and DELETE (R-02).
 */
final class JournalEntryController extends Controller
{
    /** The list of S2-05 on journal.view, with the base currency's code for the amount column. */
    public function index(ListJournalEntriesRequest $request, JournalEntryList $list): AnonymousResourceCollection
    {
        $this->authorize('viewAny', JournalEntry::class);
        $page = $list->page($request->filters());

        return JournalEntryListResource::collection($page->items())->additional(['meta' => ['page' => $page->currentPage(),
            'per_page' => $page->perPage(), 'total' => $page->total(), 'currency_code' => $list->currencyCode()]]);
    }

    public function show(JournalEntry $journalEntry): JournalEntryResource
    {
        $this->authorize('view', $journalEntry);

        return self::answer($journalEntry);
    }

    public function store(SaveJournalEntryRequest $request, PostingService $posting): JournalEntryResource
    {
        $this->authorize('create', JournalEntry::class);

        return self::answer($posting->saveDraft($request->head(), $request->lines()));
    }

    public function update(SaveJournalEntryRequest $request, JournalEntry $journalEntry, PostingService $posting): JournalEntryResource
    {
        $this->authorize('update', $journalEntry);

        return self::answer($posting->saveDraft($request->head(), $request->lines(), $journalEntry));
    }

    public function destroy(JournalEntry $journalEntry, PostingService $posting): JournalEntryDeletedResource
    {
        // The ability only: PostingService::deleteDraft answers any entry but a draft 409 entry_not_draft under its row lock (R-02).
        $this->authorize('create', JournalEntry::class);
        $posting->deleteDraft($journalEntry);

        return new JournalEntryDeletedResource(null);
    }

    /** The entry as GET /api/v1/journal-entries/{id} answers it (201 when it was just created); JournalPostController's too. */
    public static function answer(JournalEntry $entry): JournalEntryResource
    {
        return new JournalEntryResource($entry->load(['branch', 'period', 'fiscalYear', 'reversalOf', 'reversedBy', 'creator', 'poster',
            'lines.account', 'lines.partner', 'lines.costCenter', 'lines.currency']));
    }
}

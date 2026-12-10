<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Requests\ReverseJournalEntryRequest;
use App\Modules\Accounting\Http\Resources\JournalEntryResource;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\PostingService;

/**
 * Posting a draft (S2-06, journal.post) and reversing a posted entry (S2-07, journal.reverse), through
 * PostingService only (R-10). The route asks the ability; the service answers the entry's state with
 * its own code under the entry's lock (entry_not_draft, already_reversed, reverse_through_document).
 * Another company's entry is a 404 (route binding in the company).
 */
final class JournalPostController extends Controller
{
    public function post(JournalEntry $journalEntry, PostingService $posting): JournalEntryResource
    {
        $this->authorize('post', JournalEntry::class);

        return JournalEntryController::answer($posting->post($journalEntry));
    }

    /** 201 with the new reversing entry. */
    public function reverse(ReverseJournalEntryRequest $request, JournalEntry $journalEntry, PostingService $posting): JournalEntryResource
    {
        $this->authorize('reverse', JournalEntry::class);

        return JournalEntryController::answer($posting->reverse($journalEntry, (string) $request->validated('entry_date'),
            (string) $request->validated('description')));
    }
}

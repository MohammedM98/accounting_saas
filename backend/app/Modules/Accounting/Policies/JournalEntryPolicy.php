<?php

namespace App\Modules\Accounting\Policies;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Core\Models\User;
use App\Modules\Core\Policies\Policy;

/**
 * The journal entries of S2-05 to S2-07: read on journal.view; drafts written and previewed on
 * journal.create, by any holder, whoever wrote them (the audit log keeps who did it). update and
 * delete are for drafts only (R-02); the routes answer a holder of journal.create 409 entry_not_draft
 * on any other entry (SaveJournalEntryRequest, PostingService's lock), not this 403. Every method
 * answers yes or no, so a list may ask it of every row. post and reverse with an entry give the
 * `can` of the entry's answer (S2-07's actions); with none, the ability alone authorizes their routes,
 * and PostingService answers the entry's state with its own code (entry_not_draft, already_reversed,
 * reverse_through_document), as S2-06 and S2-07 list them.
 */
final class JournalEntryPolicy extends Policy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'journal.view');
    }

    public function view(User $user, JournalEntry $entry): bool
    {
        return $this->allows($user, 'journal.view');
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'journal.create');
    }

    public function update(User $user, JournalEntry $entry): bool
    {
        return $this->create($user) && $entry->status === JournalEntryStatus::Draft;
    }

    public function delete(User $user, JournalEntry $entry): bool
    {
        return $this->update($user, $entry);
    }

    public function post(User $user, ?JournalEntry $entry = null): bool
    {
        return $this->allows($user, 'journal.post') && ($entry === null || $entry->status === JournalEntryStatus::Draft);
    }

    /** A posted manual or opening entry, once (V-16); a document's entry is reversed through its document. */
    public function reverse(User $user, ?JournalEntry $entry = null): bool
    {
        return $this->allows($user, 'journal.reverse') && ($entry === null || ($entry->status === JournalEntryStatus::Posted
            && in_array($entry->type, [JournalEntryType::Manual, JournalEntryType::Opening], true) && $entry->source_type === null));
    }
}

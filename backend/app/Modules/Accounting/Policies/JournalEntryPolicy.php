<?php

namespace App\Modules\Accounting\Policies;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Enums\JournalEntryType;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Core\Models\User;
use App\Modules\Core\Policies\Policy;
use App\Support\Exceptions\ApiException;

/**
 * The journal entries of S2-05 to S2-07: read on journal.view; drafts written and previewed on
 * journal.create, by any holder, whoever wrote them (the audit log keeps who did it). update and
 * delete are for drafts only (R-02): a holder of journal.create gets 409 entry_not_draft on a posted
 * entry, as the contract answers, not a 403 that would hide the reason. post and reverse give the
 * `can` of the entry's answer (S2-07's actions).
 */
final class JournalEntryPolicy extends Policy
{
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
        return $this->create($user) && self::draft($entry);
    }

    public function delete(User $user, JournalEntry $entry): bool
    {
        return $this->update($user, $entry);
    }

    public function post(User $user, JournalEntry $entry): bool
    {
        return $this->allows($user, 'journal.post') && $entry->status === JournalEntryStatus::Draft;
    }

    /** A posted manual or opening entry, once (V-16); a document's entry is reversed through its document. */
    public function reverse(User $user, JournalEntry $entry): bool
    {
        return $this->allows($user, 'journal.reverse') && $entry->status === JournalEntryStatus::Posted
            && in_array($entry->type, [JournalEntryType::Manual, JournalEntryType::Opening], true) && $entry->source_type === null;
    }

    /** A draft, or 409 entry_not_draft (R-02), the same answer PostingService gives under its lock. */
    private static function draft(JournalEntry $entry): bool
    {
        return $entry->status === JournalEntryStatus::Draft ? true : throw new ApiException('entry_not_draft', 409);
    }
}

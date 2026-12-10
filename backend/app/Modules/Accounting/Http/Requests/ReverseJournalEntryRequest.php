<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Models\JournalEntry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The reversal dialog of S2-07 (POST /api/v1/journal-entries/{id}/reverse): a Y-m-d date not before
 * the original's, and a description; each refused with validation_failed on its field (V-16). The
 * date is compared only for an entry that can be reversed: PostingService::reverse answers the
 * entry's state first, then the date and its period again, under its locks.
 */
final class ReverseJournalEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('reverse', JournalEntry::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        /** @var JournalEntry $entry */
        $entry = $this->route('journalEntry');

        return [
            // Only on an entry the user may reverse, so an entry's state (already_reversed, reverse_through_document) answers first, as S2-07 lists it.
            'entry_date' => ['required', 'date_format:Y-m-d', Rule::when((bool) $this->user()?->can('reverse', $entry),
                'after_or_equal:'.$entry->entry_date->format('Y-m-d'))],
            'description' => ['required', 'string', 'max:500'],
        ];
    }
}

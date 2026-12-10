<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Models\JournalEntry;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The reversal dialog of S2-07 (POST /api/v1/journal-entries/{id}/reverse): a Y-m-d date not before
 * the original's, and a description; each refused with validation_failed on its field (V-16).
 * PostingService::reverse checks the entry's state and the date's period again under its locks.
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
            'entry_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$entry->entry_date->format('Y-m-d')],
            'description' => ['required', 'string', 'max:500'],
        ];
    }
}

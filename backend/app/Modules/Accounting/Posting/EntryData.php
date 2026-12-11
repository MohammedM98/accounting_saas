<?php

namespace App\Modules\Accounting\Posting;

use App\Modules\Accounting\Enums\JournalEntryType;
use Illuminate\Database\Eloquent\Model;

/**
 * An entry a document or the import posts at once through PostingService::postNew (PK-05 section 1):
 * never manual or closing. The lines are as saveDraft takes them: account_id, partner_id (required on
 * a control account, V-15), cost_center_id, description, currency_id, exchange_rate, debit, credit, the
 * amounts strings in the line's currency.
 * The source is the document that made the entry (its table is the entry's source_type), none for opening.
 */
final readonly class EntryData
{
    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function __construct(
        public JournalEntryType $type,
        public string $entryDate,
        public string $description,
        public array $lines,
        public ?int $branchId = null,
        public ?string $reference = null,
        public ?Model $source = null,
    ) {}
}

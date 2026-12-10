<?php

namespace App\Modules\Accounting\Http\Resources;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Models\JournalEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of S2-05 as JournalEntryList reads it (the names and lines_count come with the row, no
 * query of their own). A draft's totals are null, shown "—": its base amounts are fixed only at
 * posting (R-06, screens S2 point 3).
 *
 * @mixin JournalEntry
 */
final class JournalEntryListResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $draft = $this->status === JournalEntryStatus::Draft;

        return [
            'id' => $this->id,
            'number' => $this->number,
            'entry_date' => $this->entry_date->toDateString(),
            'type' => $this->type->value,
            'status' => $this->status->value,
            'description' => $this->description,
            'reference' => $this->reference,
            'total_debit' => $draft ? null : $this->total_debit,
            'total_credit' => $draft ? null : $this->total_credit,
            'lines_count' => (int) $this->getAttribute('lines_count'),
            'branch' => $this->branch_id === null ? null : ['id' => $this->branch_id, 'name' => $this->getAttribute('branch_name')],
            'created_by' => ['id' => $this->created_by, 'name' => $this->getAttribute('creator_name')],
            'posted_at' => $this->posted_at?->toJSON(),
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
        ];
    }
}

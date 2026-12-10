<?php

namespace App\Modules\Accounting\Http\Resources;

use App\Modules\Accounting\Enums\JournalEntryStatus;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Core\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One journal entry as GET /api/v1/journal-entries/{id} answers it (S2-06, S2-07), and POST and PUT
 * too. A draft has no number, period or year, and its totals are null (only posting calculates
 * them, R-06; the form shows the preview's). can tells the screen which actions to show, from the
 * user's abilities and the entry's state.
 *
 * @mixin JournalEntry
 */
final class JournalEntryResource extends JsonResource
{
    public function __construct(JournalEntry $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $draft = $this->status === JournalEntryStatus::Draft;
        $user = $request->user();
        $can = fn (string $ability) => $user instanceof User && $user->can($ability, $this->resource);

        return [
            'id' => $this->id,
            'number' => $this->number,
            'entry_date' => $this->entry_date->toDateString(),
            'type' => $this->type->value,
            'status' => $this->status->value,
            'description' => $this->description,
            'reference' => $this->reference,
            'branch' => $this->branch ? ['id' => $this->branch->id, 'name' => $this->branch->name] : null,
            'period' => $this->period ? ['id' => $this->period->id, 'name' => $this->period->name] : null,
            'fiscal_year' => $this->fiscalYear ? ['id' => $this->fiscalYear->id, 'name' => $this->fiscalYear->name] : null,
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'source_number' => null, // shortcut: the source documents' numbers come with their tables (PK-07, PK-08)
            'reversal_of' => $this->reversalOf ? ['id' => $this->reversalOf->id, 'number' => $this->reversalOf->number] : null,
            'reversed_by' => $this->reversedBy ? ['id' => $this->reversedBy->id, 'number' => $this->reversedBy->number] : null,
            'total_debit' => $draft ? null : $this->total_debit,
            'total_credit' => $draft ? null : $this->total_credit,
            'created_by' => ['id' => $this->created_by, 'name' => $this->creator?->name],
            'posted_by' => $this->posted_by === null ? null : ['id' => $this->posted_by, 'name' => $this->poster?->name],
            'posted_at' => $this->posted_at?->toJSON(),
            // update and delete are asked of drafts only: the policy answers entry_not_draft for any other.
            'can' => ['update' => $draft && $can('update'), 'post' => $can('post'), 'reverse' => $can('reverse'), 'delete' => $draft && $can('delete')],
            'lines' => $this->lines->map(fn (JournalLine $line) => (new JournalLineResource($line))->toArray($request))->all(),
        ];
    }
}

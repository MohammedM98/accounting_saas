<?php

namespace App\Modules\Accounting\Http\Resources;

use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Queries\PeriodDrafts;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A period of S2-04 (docs/packages/PK-04.md section 1): its dates as Y-m-d, the user who locked it,
 * and the count of drafts dated in it, which PeriodDrafts gives (none while config/period_drafts.php is empty).
 *
 * @mixin Period
 */
final class PeriodResource extends JsonResource
{
    public function __construct(Period $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'fiscal_year_id' => $this->fiscal_year_id,
            'number' => $this->number,
            'name' => $this->name,
            'start_date' => $this->start_date->toDateString(),
            'end_date' => $this->end_date->toDateString(),
            'status' => $this->status->value,
            'locked_at' => $this->locked_at?->toJSON(),
            'locked_by' => $this->locked_by === null ? null : ['id' => $this->locked_by, 'name' => $this->locker?->name],
            'drafts_count' => app(PeriodDrafts::class)->count($this->resource),
        ];
    }
}

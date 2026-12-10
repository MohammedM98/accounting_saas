<?php

namespace App\Modules\Accounting\Http\Resources;

use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\Period;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A year of S2-04 (docs/packages/PK-04.md section 1): its dates as Y-m-d, the user who closed it,
 * and closing_entry {id, number} of a closed year's entry (null without one); with its periods when they are loaded
 * (the answer of POST). PK-04-P3-08's PeriodResource gives a period's full fields.
 *
 * @mixin FiscalYear
 */
final class FiscalYearResource extends JsonResource
{
    public function __construct(FiscalYear $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'start_date' => $this->start_date->toDateString(),
            'end_date' => $this->end_date->toDateString(),
            'status' => $this->status->value,
            'closed_at' => $this->closed_at?->toJSON(),
            'closed_by' => $this->closed_by === null ? null : ['id' => $this->closed_by, 'name' => $this->closer?->name],
            'closing_entry' => $this->closing_entry_id === null ? null : ['id' => $this->closing_entry_id, 'number' => $this->closingEntry?->number],
            'periods' => $this->whenLoaded('periods', fn () => $this->periods->map(fn (Period $period) => [
                'id' => $period->id,
                'number' => $period->number,
                'name' => $period->name,
                'start_date' => $period->start_date->toDateString(),
                'end_date' => $period->end_date->toDateString(),
                'status' => $period->status->value,
            ])->all()),
        ];
    }
}

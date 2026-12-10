<?php

namespace App\Modules\Accounting\Http\Resources;

use App\Modules\Accounting\Models\Period;
use App\Modules\Accounting\Services\EntryTotals;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The answer of POST /api/v1/journal-entries/preview (S2-06): each line read, by its line_no, with its
 * base amounts; the totals and the difference before the rounding line, the rounding line, balanced
 * after it, and the period of the date (null outside every year). Every figure is the server's.
 */
final class JournalPreviewResource extends JsonResource
{
    /** @param  list<int>  $lineNos  the line_no of each line of $totals, in order */
    public function __construct(EntryTotals $totals, private readonly array $lineNos, private readonly ?Period $period)
    {
        parent::__construct($totals);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var EntryTotals $totals */
        $totals = $this->resource;

        return [
            'lines' => array_map(fn (int $no, array $line) => ['line_no' => $no, ...$line], $this->lineNos, $totals->lines),
            'total_debit' => $totals->totalDebit,
            'total_credit' => $totals->totalCredit,
            'difference' => $totals->difference,
            'rounding_line' => $totals->roundingLine,
            'balanced' => $totals->balanced,
            'period' => $this->period ? ['id' => $this->period->id, 'name' => $this->period->name] : null,
        ];
    }
}

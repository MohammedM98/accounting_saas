<?php

namespace App\Modules\Accounting\Queries;

use App\Modules\Accounting\Models\Period;
use Illuminate\Database\Eloquent\Model;

/**
 * The drafts dated in a period (drafts_count of S2-04): draft journal entries, invoices and vouchers,
 * from the sources of config/period_drafts.php, read through their models so the company filter applies.
 */
final class PeriodDrafts
{
    public function count(Period $period): int
    {
        $count = 0;
        /** @var list<array{class-string<Model>, string}> $sources */
        $sources = config('period_drafts', []);
        foreach ($sources as [$model, $date]) {
            $count += $model::query()->where('status', 'draft')
                ->whereBetween($date, [$period->start_date->toDateString(), $period->end_date->toDateString()])->count();
        }

        return $count;
    }
}

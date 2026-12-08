<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Enums\FiscalYearStatus;
use App\Modules\Accounting\Enums\PeriodStatus;
use App\Modules\Accounting\Models\FiscalYear;
use App\Modules\Accounting\Models\Period;
use App\Support\AuditLogger;
use App\Support\Exceptions\ApiException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Locks and unlocks the periods of S2-04 in order (V-06): a period locks only when every earlier one
 * of its year is locked, and only the last locked period of an open year unlocks; else 409
 * period_lock_order. Each runs in one transaction under the row locks of the year, then its periods
 * (the order of FiscalYearService::delete, and the period lock PostingService takes in PK-05, R-03),
 * so two locks at once run one after the other and the second sees the first. One audit row each,
 * locked or unlocked, in place of the model's updated row.
 */
final class PeriodLockService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function lock(Period $period): Period
    {
        return $this->change($period, PeriodStatus::Locked, fn (Period $p, Collection $periods) => $p->status === PeriodStatus::Open
            && $periods->every(fn (Period $earlier) => $earlier->number >= $p->number || $earlier->status === PeriodStatus::Locked));
    }

    public function unlock(Period $period): Period
    {
        return $this->change($period, PeriodStatus::Open, fn (Period $p, Collection $periods) => $p->status === PeriodStatus::Locked
            && $periods->every(fn (Period $later) => $later->number <= $p->number || $later->status === PeriodStatus::Open));
    }

    /** @param  callable(Period, Collection<int, Period>): bool  $allowed  V-06 for the period, read again under the locks, among its year's periods */
    private function change(Period $period, PeriodStatus $to, callable $allowed): Period
    {
        return DB::transaction(function () use ($period, $to, $allowed): Period {
            $year = FiscalYear::query()->lockForUpdate()->findOrFail($period->fiscal_year_id);
            $periods = Period::query()->where('fiscal_year_id', $year->id)->orderBy('number')->lockForUpdate()->get();
            /** @var Period $period */
            $period = $periods->firstOrFail('id', $period->id);
            if ($year->status !== FiscalYearStatus::Open || ! $allowed($period, $periods)) {
                throw new ApiException('period_lock_order', 409);
            }

            $old = self::lockFields($period);
            $locking = $to === PeriodStatus::Locked;
            // Quietly: the audit row is locked or unlocked, not the model's updated.
            $period->forceFill(['status' => $to, 'locked_at' => $locking ? now() : null, 'locked_by' => $locking ? Auth::id() : null])->saveQuietly();
            $this->audit->log($locking ? 'locked' : 'unlocked', $period, $old, self::lockFields($period));

            return $period->load('locker:id,name');
        });
    }

    /** @return array{status: string, locked_at: string|null, locked_by: int|null} */
    private static function lockFields(Period $period): array
    {
        return ['status' => $period->status->value, 'locked_at' => $period->locked_at?->toJSON(), 'locked_by' => $period->locked_by];
    }
}
